<?php

use Illuminate\Filesystem\Filesystem;
use Stats4sd\OdkLink\Core\Contracts\AdministratorResolver;
use Stats4sd\OdkLink\Core\Contracts\ChoiceListCsvProvider;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Contracts\OdkLinkAuthorizer;
use Stats4sd\OdkLink\Core\Contracts\OperationNotifier;
use Stats4sd\OdkLink\Core\Contracts\PlatformUser;
use Stats4sd\OdkLink\Core\Contracts\SubmissionProcessor;
use Stats4sd\OdkLink\Core\Exceptions\HostNotConfigured;
use Stats4sd\OdkLink\Core\Host\HostConfiguration;
use Stats4sd\OdkLink\Core\OdkLinkCoreServiceProvider;
use Stats4sd\OdkLink\Core\Tests\Models\Note;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\HostDouble;
use Symfony\Component\Process\Process;

/*
 * F31 / L74: every missing host precondition is reported by name, all at once, and never by breaking a
 * console command that has to run before the host is configured.
 */

class HostModelWithStringKey extends HostDouble
{
    protected $keyType = 'string';

    public $incrementing = false;
}

abstract class AbstractHostModel extends HostDouble {}

class HostModelNeedingAnArgument extends HostDouble
{
    public function __construct(string $required)
    {
        parent::__construct();
    }
}

function setConfig(string $key, mixed $value): Closure
{
    return fn () => config()->set($key, $value);
}

/** A disposable Laravel host that registers only the core provider, with the package's published config. */
function disposableHost(Closure $run): void
{
    $directory = sys_get_temp_dir() . '/odk-host-' . bin2hex(random_bytes(6));

    foreach (['bootstrap/cache', 'config', 'storage/framework/cache', 'storage/framework/views', 'storage/framework/sessions', 'storage/logs'] as $path) {
        mkdir("{$directory}/{$path}", 0777, true);
    }

    $autoload = realpath(__DIR__ . '/../../../vendor/autoload.php');
    $provider = OdkLinkCoreServiceProvider::class;

    file_put_contents("{$directory}/bootstrap/app.php", '<?php return Illuminate\\Foundation\\Application::configure(basePath: ' . var_export($directory, true) . ')->withProviders([' . var_export($provider, true) . '])->withExceptions()->create();');
    file_put_contents("{$directory}/artisan", '<?php require ' . var_export($autoload, true) . '; $app = require __DIR__ . "/bootstrap/app.php"; exit($app->handleCommand(new Symfony\\Component\\Console\\Input\\ArgvInput));');
    file_put_contents("{$directory}/request.php", '<?php require ' . var_export($autoload, true) . '; $app = require __DIR__ . "/bootstrap/app.php";'
        . ' $response = $app->make(Illuminate\\Contracts\\Http\\Kernel::class)->handle(Illuminate\\Http\\Request::create("/no-such-page", "GET", server: ["HTTP_ACCEPT" => "application/json"]));'
        . ' echo $response->getStatusCode(), "\n", $response->getContent();');

    try {
        $run($directory);
    } finally {
        (new Filesystem)->deleteDirectory($directory);
    }
}

it('finds nothing wrong with a configured host', function () {
    expect(HostConfiguration::problems())->toBe([]);

    HostConfiguration::assertValid();
});

it('reports a fault by its code and message', function (string $code, string $message, Closure $breakHost) {
    $breakHost();

    $problems = HostConfiguration::problems();

    expect($problems)->toHaveCount(1)
        ->and($problems[0]->code)->toBe($code)
        ->and($problems[0]->message)->toBe($message)
        ->and($problems[0]->isError())->toBeTrue();

    expect(fn () => HostConfiguration::assertValid())->toThrow(HostNotConfigured::class, "- [{$code}] {$message}");
})->with([
    'owner_model.missing' => ['owner_model.missing', 'odk-link.models.form_owner is not set. Set ODK_FORM_OWNER_MODEL to your owner model.', setConfig('odk-link.models.form_owner', null)],
    'owner_model.invalid, no such class' => ['owner_model.invalid', 'odk-link.models.form_owner [Acme\Missing] must be a concrete Eloquent model.', setConfig('odk-link.models.form_owner', 'Acme\Missing')],
    'owner_model.invalid, not a model' => ['owner_model.invalid', 'odk-link.models.form_owner [stdClass] must be a concrete Eloquent model.', setConfig('odk-link.models.form_owner', stdClass::class)],
    'owner_model.invalid, abstract' => ['owner_model.invalid', 'odk-link.models.form_owner [AbstractHostModel] must be a concrete Eloquent model.', setConfig('odk-link.models.form_owner', AbstractHostModel::class)],
    'owner_model.invalid, constructor argument' => ['owner_model.invalid', 'odk-link.models.form_owner [HostModelNeedingAnArgument] must be a concrete Eloquent model.', setConfig('odk-link.models.form_owner', HostModelNeedingAnArgument::class)],
    'owner_model.invalid, not a class name' => ['owner_model.invalid', 'odk-link.models.form_owner [array] must be a concrete Eloquent model.', setConfig('odk-link.models.form_owner', [Team::class])],
    'owner_model.contract' => ['owner_model.contract', '[' . Note::class . '] must implement ' . FormOwner::class . ' (isActiveOwner, receivesTemplate, ownerName).', setConfig('odk-link.models.form_owner', Note::class)],
    'owner_model.key' => ['owner_model.key', '[HostModelWithStringKey] must use an auto-incrementing integer key. ODK Link reserves owner key 0 for shared rows.', setConfig('odk-link.models.form_owner', HostModelWithStringKey::class)],
    'user_model.missing' => ['user_model.missing', 'odk-link.models.user_model is not set. Set ODK_USER_MODEL to your user model.', setConfig('odk-link.models.user_model', '')],
    'user_model.invalid' => ['user_model.invalid', 'odk-link.models.user_model [stdClass] must be a concrete Eloquent model.', setConfig('odk-link.models.user_model', stdClass::class)],
    'user_model.contract' => ['user_model.contract', '[' . Team::class . '] must implement ' . PlatformUser::class . ' (use the Notifiable trait).', setConfig('odk-link.models.user_model', Team::class)],
    'user_model.key' => ['user_model.key', '[HostModelWithStringKey] must use an auto-incrementing integer key.', setConfig('odk-link.models.user_model', HostModelWithStringKey::class)],
    'contract.authorizer' => ['contract.authorizer', 'odk-link.contracts.authorizer [stdClass] must be an instantiable implementation of ' . OdkLinkAuthorizer::class . '.', setConfig('odk-link.contracts.authorizer', stdClass::class)],
    'contract.authorizer, an interface' => ['contract.authorizer', 'odk-link.contracts.authorizer [' . OdkLinkAuthorizer::class . '] must be an instantiable implementation of ' . OdkLinkAuthorizer::class . '.', setConfig('odk-link.contracts.authorizer', OdkLinkAuthorizer::class)],
    'contract.submission_processor' => ['contract.submission_processor', 'odk-link.contracts.submission_processor [Acme\Missing] must be an instantiable implementation of ' . SubmissionProcessor::class . '.', setConfig('odk-link.contracts.submission_processor', 'Acme\Missing')],
    'contract.administrators' => ['contract.administrators', 'odk-link.contracts.administrators [' . Team::class . '] must be an instantiable implementation of ' . AdministratorResolver::class . '.', setConfig('odk-link.contracts.administrators', Team::class)],
    'contract.operation_notifier' => ['contract.operation_notifier', 'odk-link.contracts.operation_notifier [bool] must be an instantiable implementation of ' . OperationNotifier::class . '.', setConfig('odk-link.contracts.operation_notifier', false)],
    'contract.choice_list_csv' => ['contract.choice_list_csv', 'odk-link.contracts.choice_list_csv [stdClass] must be an instantiable implementation of ' . ChoiceListCsvProvider::class . '.', setConfig('odk-link.contracts.choice_list_csv', stdClass::class)],
    'storage.disk.missing, unknown disk' => ['storage.disk.missing', 'odk-link.storage.disk [backups] is not defined in config/filesystems.php.', setConfig('odk-link.storage.disk', 'backups')],
    'storage.disk.missing, not set' => ['storage.disk.missing', 'odk-link.storage.disk [null] is not defined in config/filesystems.php.', setConfig('odk-link.storage.disk', null)],
    'storage.disk.public, the public disk' => ['storage.disk.public', 'odk-link.storage.disk [public] is publicly readable. Workbooks and submission files need a private disk.', setConfig('odk-link.storage.disk', 'public')],
    'storage.disk.public, public visibility' => ['storage.disk.public', 'odk-link.storage.disk [bucket] is publicly readable. Workbooks and submission files need a private disk.', function () {
        config()->set('filesystems.disks.bucket', ['driver' => 's3', 'bucket' => 'files', 'visibility' => 'public']);
        config()->set('odk-link.storage.disk', 'bucket');
    }],
    'storage.disk.public, a root under public/' => ['storage.disk.public', 'odk-link.storage.disk [uploads] is publicly readable. Workbooks and submission files need a private disk.', function () {
        config()->set('filesystems.disks.uploads', ['driver' => 'local', 'root' => public_path('uploads/odk')]);
        config()->set('odk-link.storage.disk', 'uploads');
    }],
    'storage.disk.public, a root under storage/app/public' => ['storage.disk.public', 'odk-link.storage.disk [linked] is publicly readable. Workbooks and submission files need a private disk.', function () {
        config()->set('filesystems.disks.linked', ['driver' => 'local', 'root' => storage_path('app/private/../public/odk')]);
        config()->set('odk-link.storage.disk', 'linked');
    }],
    ...collect(HostConfiguration::LEGACY_KEYS)->mapWithKeys(fn (string $key) => [
        "config.legacy.{$key}" => ["config.legacy.{$key}", "Remove odk-link.{$key} from config/odk-link.php: it is no longer used. See UPGRADING.md.", setConfig("odk-link.{$key}", null)],
    ])->all(),
]);

it('reports limits for ODK Central requests that an operation could not survive', function (Closure $breakHost, int $half = 300) {
    $breakHost();

    $problems = HostConfiguration::problems();

    expect(array_map(fn ($problem) => [$problem->code, $problem->isError()], $problems))->toBe([['central.http_timeouts', true]])
        ->and($problems[0]->message)->toBe("odk-link.odk.http: connect_timeout, timeout, upload_timeout and get_attempts must be whole numbers above zero, and upload_timeout and get_attempts x timeout must each be below {$half} seconds, half of odk-link.operations.running_timeout.");
})->with([
    'a connect timeout of zero' => [setConfig('odk-link.odk.http.connect_timeout', 0)],
    'a timeout that is not a whole number' => [setConfig('odk-link.odk.http.timeout', '30')],
    'no upload timeout' => [setConfig('odk-link.odk.http.upload_timeout', null)],
    'a negative number of attempts' => [setConfig('odk-link.odk.http.get_attempts', -1)],
    'an upload that may take half of an operation' => [setConfig('odk-link.odk.http.upload_timeout', 300)],
    'reads that may together take half of an operation' => [setConfig('odk-link.odk.http.timeout', 100)],
    'an operation too short for the defaults' => [setConfig('odk-link.operations.running_timeout', 180), 90],
]);

it('accepts the default limits, limits just inside half of an operation, and a published config without them', function (Closure $configure) {
    $configure();

    expect(HostConfiguration::problems())->toBe([]);
})->with([
    'the defaults' => [fn () => null],
    'an upload one second inside' => [setConfig('odk-link.odk.http.upload_timeout', 299)],
    'reads one second inside' => [setConfig('odk-link.odk.http', ['connect_timeout' => 5, 'timeout' => 149, 'upload_timeout' => 120, 'get_attempts' => 2])],
    'no http block, as a config published before C5 has' => [setConfig('odk-link.odk.http', null)],
]);

it('knows every legacy key the design removes', function () {
    expect(HostConfiguration::LEGACY_KEYS)->toBe([
        'models.registry', 'contracts.role_resolver', 'contracts.current_owner_resolver', 'storage.xlsforms', 'storage.media',
        'owners.main_type', 'odk.aggregator', 'odk.project-password', 'odk.base_endpoint',
        'submission.process_method', 'submission.foreign_key_process_method',
    ]);
});

it('accepts a private disk and a null contract, which selects the default', function () {
    config()->set('filesystems.disks.vault', ['driver' => 's3', 'bucket' => 'private-files']);
    config()->set('odk-link.storage.disk', 'vault');
    config()->set('odk-link.contracts', ['authorizer' => null, 'submission_processor' => null]);

    expect(HostConfiguration::problems())->toBe([]);
});

it('lists every fault at once, in a stable order', function () {
    config()->set('odk-link.models.form_owner', null);
    config()->set('odk-link.models.user_model', Team::class);
    config()->set('odk-link.contracts.authorizer', stdClass::class);
    config()->set('odk-link.storage.disk', 'public');
    config()->set('odk-link.storage.media', 'public');
    config()->set('odk-link.odk.base_endpoint', 'https://central.test/v1');

    expect(array_column(HostConfiguration::problems(), 'code'))->toBe([
        'owner_model.missing',
        'user_model.contract',
        'contract.authorizer',
        'storage.disk.public',
        'config.legacy.storage.media',
        'config.legacy.odk.base_endpoint',
    ]);

    expect(fn () => HostConfiguration::assertValid())->toThrow(function (HostNotConfigured $exception) {
        expect($exception->problems)->toHaveCount(6)
            ->and($exception->getMessage())->toStartWith("ODK Link is not configured:\n- [owner_model.missing] ")
            ->and(substr_count($exception->getMessage(), "\n- ["))->toBe(6);
    });
});

it('does not throw when the provider boots in the console with a broken host', function () {
    config()->set('odk-link.models.form_owner', null);

    expect(app()->runningInConsole())->toBeTrue();

    app()->getProvider(OdkLinkCoreServiceProvider::class)->packageBooted();

    $this->artisan('list')->assertSuccessful();
});

it('throws when the provider boots outside the console with a broken host', function () {
    config()->set('odk-link.models.form_owner', null);
    config()->set('odk-link.storage.disk', 'public');
    (fn () => $this->isRunningInConsole = false)->call(app());

    expect(fn () => app()->getProvider(OdkLinkCoreServiceProvider::class)->packageBooted())->toThrow(function (HostNotConfigured $exception) {
        expect(array_column($exception->problems, 'code'))->toBe(['owner_model.missing', 'storage.disk.public']);
    });
});

it('boots outside the console without complaint when the host is configured', function () {
    (fn () => $this->isRunningInConsole = false)->call(app());

    app()->getProvider(OdkLinkCoreServiceProvider::class)->packageBooted();

    expect(HostConfiguration::problems())->toBe([]);
});

it('runs console commands on an unconfigured host and fails its first HTTP request naming every missing piece', function () {
    disposableHost(function (string $directory) {
        $console = new Process([PHP_BINARY, "{$directory}/artisan", 'list'], $directory);
        $console->mustRun();

        expect($console->getOutput())->toContain('odk-link:check');

        $request = new Process([PHP_BINARY, "{$directory}/request.php"], $directory, ['APP_RUNNING_IN_CONSOLE' => 'false', 'APP_DEBUG' => 'true', 'LOG_CHANNEL' => 'null']);
        $request->mustRun();
        [$status, $body] = explode("\n", $request->getOutput(), 2);
        $message = json_decode($body, true)['message'];

        expect($status)->toBe('500')
            ->and($message)->toContain('[owner_model.missing] odk-link.models.form_owner is not set. Set ODK_FORM_OWNER_MODEL to your owner model.')
            ->and($message)->toContain('[user_model.missing] odk-link.models.user_model is not set. Set ODK_USER_MODEL to your user model.');
    });
});

it('serves an HTTP request on a host that has done the documented configuration', function () {
    disposableHost(function (string $directory) {
        $request = new Process([PHP_BINARY, "{$directory}/request.php"], $directory, [
            'APP_RUNNING_IN_CONSOLE' => 'false',
            'APP_DEBUG' => 'true',
            'LOG_CHANNEL' => 'null',
            'ODK_FORM_OWNER_MODEL' => Team::class,
            'ODK_USER_MODEL' => User::class,
        ]);
        $request->mustRun();

        expect(explode("\n", $request->getOutput(), 2)[0])->toBe('404');
    });
});
