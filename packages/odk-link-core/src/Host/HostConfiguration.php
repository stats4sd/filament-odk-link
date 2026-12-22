<?php

namespace Stats4sd\OdkLink\Core\Host;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use ReflectionClass;
use Stats4sd\OdkLink\Core\Central\CentralTimeouts;
use Stats4sd\OdkLink\Core\Contracts\AdministratorResolver;
use Stats4sd\OdkLink\Core\Contracts\ChoiceListCsvProvider;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Contracts\OdkLinkAuthorizer;
use Stats4sd\OdkLink\Core\Contracts\OperationNotifier;
use Stats4sd\OdkLink\Core\Contracts\PlatformUser;
use Stats4sd\OdkLink\Core\Contracts\SubmissionProcessor;
use Stats4sd\OdkLink\Core\Exceptions\HostNotConfigured;

/**
 * The static half of host validation: configuration only, no database, so it is safe at boot, during
 * `migrate`, `config:cache` and `package:discover`. The database half is HostEnvironment.
 *
 * Every problem is collected, so the host sees the whole list at once.
 */
final class HostConfiguration
{
    /** The host contracts resolved from `odk-link.contracts.*`. A missing or null entry selects the package default. */
    public const array CONTRACTS = [
        'authorizer' => OdkLinkAuthorizer::class,
        'submission_processor' => SubmissionProcessor::class,
        'administrators' => AdministratorResolver::class,
        'operation_notifier' => OperationNotifier::class,
        'choice_list_csv' => ChoiceListCsvProvider::class,
    ];

    /** Config keys the package no longer reads. A host that still has one has not finished upgrading. */
    public const array LEGACY_KEYS = [
        'models.registry',
        'contracts.role_resolver',
        'contracts.current_owner_resolver',
        'storage.xlsforms',
        'storage.media',
        'owners.main_type',
        'odk.aggregator',
        'odk.project-password',
        'odk.base_endpoint',
        'submission.process_method',
        'submission.foreign_key_process_method',
    ];

    private const array OWNER = [
        'code' => 'owner_model',
        'key' => 'models.form_owner',
        'env' => 'ODK_FORM_OWNER_MODEL',
        'role' => 'owner',
        'contract' => FormOwner::class,
        'contractHint' => 'isActiveOwner, receivesTemplate, ownerName',
        'keyReason' => ' ODK Link reserves owner key 0 for shared rows.',
    ];

    private const array USER = [
        'code' => 'user_model',
        'key' => 'models.user_model',
        'env' => 'ODK_USER_MODEL',
        'role' => 'user',
        'contract' => PlatformUser::class,
        'contractHint' => 'use the Notifiable trait',
        'keyReason' => '',
    ];

    /** @return list<Precondition> */
    public static function problems(): array
    {
        return [
            ...self::modelProblems(self::OWNER),
            ...self::modelProblems(self::USER),
            ...self::contractProblems(),
            ...self::storageProblems(),
            ...self::centralTimeoutProblems(),
            ...self::legacyProblems(),
        ];
    }

    /** @throws HostNotConfigured */
    public static function assertValid(): void
    {
        $problems = self::problems();

        if ($problems !== []) {
            throw HostNotConfigured::because($problems);
        }
    }

    /** The problem with one configured contract class, or null when it is usable. A null value selects the default. */
    public static function contractProblem(string $name): ?Precondition
    {
        $class = config("odk-link.contracts.{$name}");
        $contract = self::CONTRACTS[$name];

        if ($class === null) {
            return null;
        }

        if (is_string($class) && class_exists($class) && is_a($class, $contract, true) && (new ReflectionClass($class))->isInstantiable()) {
            return null;
        }

        return Precondition::error(
            "contract.{$name}",
            'odk-link.contracts.' . $name . ' [' . self::describe($class) . "] must be an instantiable implementation of {$contract}.",
        );
    }

    /**
     * @param  array{code: string, key: string, env: string, role: string, contract: class-string, contractHint: string, keyReason: string}  $host
     * @return list<Precondition>
     */
    private static function modelProblems(array $host): array
    {
        $key = "odk-link.{$host['key']}";
        $class = config($key);

        if ($class === null || $class === '') {
            return [Precondition::error("{$host['code']}.missing", "{$key} is not set. Set {$host['env']} to your {$host['role']} model.")];
        }

        if (! self::isConcreteModel($class)) {
            return [Precondition::error("{$host['code']}.invalid", "{$key} [" . self::describe($class) . '] must be a concrete Eloquent model.')];
        }

        $problems = [];

        if (! is_a($class, $host['contract'], true)) {
            $problems[] = Precondition::error("{$host['code']}.contract", "[{$class}] must implement {$host['contract']} ({$host['contractHint']}).");
        }

        $model = new $class;

        if ($model->getKeyType() !== 'int' || ! $model->getIncrementing()) {
            $problems[] = Precondition::error("{$host['code']}.key", "[{$class}] must use an auto-incrementing integer key.{$host['keyReason']}");
        }

        return $problems;
    }

    /**
     * A class that exists, extends Model and can be built with no arguments.
     *
     * @phpstan-assert-if-true class-string<Model> $class
     */
    public static function isConcreteModel(mixed $class): bool
    {
        if (! is_string($class) || ! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            return false;
        }

        $reflection = new ReflectionClass($class);

        return $reflection->isInstantiable() && ($reflection->getConstructor()?->getNumberOfRequiredParameters() ?? 0) === 0;
    }

    /** @return list<Precondition> */
    private static function contractProblems(): array
    {
        return array_values(array_filter(array_map(self::contractProblem(...), array_keys(self::CONTRACTS))));
    }

    /**
     * Why `odk-link.storage.disk` cannot hold private files, if it cannot.
     *
     * @return list<Precondition>
     */
    public static function storageProblems(): array
    {
        $name = config('odk-link.storage.disk');
        $disk = is_string($name) && $name !== '' ? config("filesystems.disks.{$name}") : null;

        if (! is_array($disk)) {
            return [Precondition::error('storage.disk.missing', 'odk-link.storage.disk [' . self::describe($name) . '] is not defined in config/filesystems.php.')];
        }

        if ($name === 'public' || ($disk['visibility'] ?? null) === 'public' || self::isServedFromThePublicDirectory($disk)) {
            return [Precondition::error('storage.disk.public', "odk-link.storage.disk [{$name}] is publicly readable. Workbooks and submission files need a private disk.")];
        }

        return [];
    }

    /** @param  array<string, mixed>  $disk */
    private static function isServedFromThePublicDirectory(array $disk): bool
    {
        if (($disk['driver'] ?? null) !== 'local' || ! is_string($disk['root'] ?? null)) {
            return false;
        }

        $root = self::normalisePath($disk['root']);

        foreach ([public_path(), storage_path('app/public')] as $publicDirectory) {
            $publicDirectory = self::normalisePath($publicDirectory);

            if ($root === $publicDirectory || str_starts_with($root, $publicDirectory . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves symlinks when the directory exists and `.` and `..` segments either way, so a disguised
     * path to the public directory is still caught before the directory is created.
     */
    private static function normalisePath(string $path): string
    {
        $segments = [];

        foreach (explode('/', str_replace('\\', '/', realpath($path) ?: $path)) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return '/' . implode('/', $segments);
    }

    /**
     * The limits of a request to ODK Central. A run that waits on one request for longer than half of
     * `operations.running_timeout` could be taken over while it is still working.
     *
     * @return list<Precondition>
     */
    private static function centralTimeoutProblems(): array
    {
        $limits = [
            'connect_timeout' => config('odk-link.odk.http.connect_timeout', CentralTimeouts::ConnectTimeout),
            'timeout' => config('odk-link.odk.http.timeout', CentralTimeouts::Timeout),
            'upload_timeout' => config('odk-link.odk.http.upload_timeout', CentralTimeouts::UploadTimeout),
            'get_attempts' => config('odk-link.odk.http.get_attempts', CentralTimeouts::GetAttempts),
        ];

        $half = intdiv(max(0, (int) config('odk-link.operations.running_timeout', 600)), 2);

        foreach ($limits as $limit) {
            if (! is_int($limit) || $limit < 1) {
                return [self::centralTimeoutProblem($half)];
            }
        }

        return $limits['upload_timeout'] < $half && $half > $limits['get_attempts'] * $limits['timeout']
            ? []
            : [self::centralTimeoutProblem($half)];
    }

    private static function centralTimeoutProblem(int $half): Precondition
    {
        return Precondition::error('central.http_timeouts', "odk-link.odk.http: connect_timeout, timeout, upload_timeout and get_attempts must be whole numbers above zero, and upload_timeout and get_attempts x timeout must each be below {$half} seconds, half of odk-link.operations.running_timeout.");
    }

    /** @return list<Precondition> */
    private static function legacyProblems(): array
    {
        $config = (array) config('odk-link', []);
        $problems = [];

        foreach (self::LEGACY_KEYS as $key) {
            if (Arr::has($config, $key)) {
                $problems[] = Precondition::error("config.legacy.{$key}", "Remove odk-link.{$key} from config/odk-link.php: it is no longer used. See UPGRADING.md.");
            }
        }

        return $problems;
    }

    private static function describe(mixed $value): string
    {
        return is_string($value) ? $value : get_debug_type($value);
    }
}
