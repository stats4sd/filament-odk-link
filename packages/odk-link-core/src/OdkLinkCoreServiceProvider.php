<?php

namespace Stats4sd\OdkLink\Core;

use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Spatie\LaravelPackageTools\Commands\InstallCommand;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\DenyAllAuthorizer;
use Stats4sd\OdkLink\Core\Central\CentralClient;
use Stats4sd\OdkLink\Core\Central\CentralConnection;
use Stats4sd\OdkLink\Core\Central\CentralSessions;
use Stats4sd\OdkLink\Core\Central\CentralWorkbookChecker;
use Stats4sd\OdkLink\Core\Central\WorkbookChecker;
use Stats4sd\OdkLink\Core\Commands\CheckCommand;
use Stats4sd\OdkLink\Core\Commands\CloseExpiredOperationsCommand;
use Stats4sd\OdkLink\Core\Commands\InstallLanguagesCommand;
use Stats4sd\OdkLink\Core\Contracts\AdministratorResolver;
use Stats4sd\OdkLink\Core\Contracts\ChoiceListCsvProvider;
use Stats4sd\OdkLink\Core\Contracts\OdkLinkAuthorizer;
use Stats4sd\OdkLink\Core\Contracts\OperationNotifier;
use Stats4sd\OdkLink\Core\Contracts\SubmissionProcessor;
use Stats4sd\OdkLink\Core\Events\FormDraftDeployed;
use Stats4sd\OdkLink\Core\Events\FormPublished;
use Stats4sd\OdkLink\Core\Events\OperationFailed;
use Stats4sd\OdkLink\Core\Events\TemplateImportCompleted;
use Stats4sd\OdkLink\Core\Forms\Build\DefaultChoiceListCsv;
use Stats4sd\OdkLink\Core\Forms\Build\EntityListAttachments;
use Stats4sd\OdkLink\Core\Forms\Build\UnavailableEntityListAttachments;
use Stats4sd\OdkLink\Core\Host\HostConfiguration;
use Stats4sd\OdkLink\Core\Imports\Template\DatabaseFormModuleSynchroniser;
use Stats4sd\OdkLink\Core\Imports\Template\FormModuleSynchroniser;
use Stats4sd\OdkLink\Core\Listeners\AnnounceTemplateImportFailure;
use Stats4sd\OdkLink\Core\Listeners\RestoreConsumedStaleMark;
use Stats4sd\OdkLink\Core\Listeners\SendFormOperationCompletedNotification;
use Stats4sd\OdkLink\Core\Listeners\SendOperationFailureNotification;
use Stats4sd\OdkLink\Core\Listeners\SendTemplateImportCompletedNotification;
use Stats4sd\OdkLink\Core\Support\ConfiguredContracts;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Stats4sd\OdkLink\Core\Support\NoAdministrators;
use Stats4sd\OdkLink\Core\Support\NullOperationNotifier;
use Stats4sd\OdkLink\Core\Support\NullSubmissionProcessor;

class OdkLinkCoreServiceProvider extends PackageServiceProvider
{
    public static string $name = 'odk-link';

    public function configurePackage(Package $package): void
    {
        $package->name(static::$name)
            ->hasConfigFile()
            ->hasTranslations()
            ->hasCommands($this->getCommands())
            ->hasMigrations($this->getMigrations())
            ->hasInstallCommand(function (InstallCommand $command) {
                $command
                    ->publishConfigFile()
                    ->publishMigrations()
                    ->askToRunMigrations()
                    ->endWith(fn (InstallCommand $command) => $this->finishInstall($command));
            });
    }

    public function registeringPackage(): void
    {
        foreach ([
            OdkLinkAuthorizer::class => ['authorizer', DenyAllAuthorizer::class],
            SubmissionProcessor::class => ['submission_processor', NullSubmissionProcessor::class],
            AdministratorResolver::class => ['administrators', NoAdministrators::class],
            OperationNotifier::class => ['operation_notifier', NullOperationNotifier::class],
            ChoiceListCsvProvider::class => ['choice_list_csv', DefaultChoiceListCsv::class],
        ] as $contract => [$name, $default]) {
            $this->app->bind($contract, fn ($app) => $app->make(ConfiguredContracts::class)->resolve($app, $name, $contract, $default));
        }

        $this->app->singleton(AccessGate::class);
        $this->app->bind(FormModuleSynchroniser::class, DatabaseFormModuleSynchroniser::class);
        // Entity lists are delivered from C8 on: until then a form that refers to one is refused at build.
        $this->app->bind(EntityListAttachments::class, UnavailableEntityListAttachments::class);

        // The connection is read when something is about to send a request, and refuses there when ODK Central
        // is not configured. The client is not a singleton: a test or a later release may use another connection.
        $this->app->bind(CentralConnection::class, fn (): CentralConnection => CentralConnection::required());
        $this->app->bind(CentralClient::class);
        $this->app->singleton(CentralSessions::class);
        $this->app->singleton(WorkbookChecker::class, CentralWorkbookChecker::class);
    }

    /**
     * Merges the package's morph aliases into Eloquent's map. It never enforces or requires the map, so a
     * host's unmapped polymorphic models keep working, and host models are never added to it.
     *
     * Outside the console the host configuration is asserted here, so the first web request names every
     * missing piece. In the console nothing is thrown at boot, because `odk-link:install`, `vendor:publish`,
     * `config:cache` and `package:discover` run before the host is configured: package commands,
     * package migrations and jobs assert for themselves.
     */
    public function packageBooted(): void
    {
        Relation::morphMap(MorphAliases::MAP);

        if (! $this->app->runningInConsole()) {
            HostConfiguration::assertValid();
        }

        // First, so a form reads as out of date again before anyone is told its deployment failed.
        Event::listen(OperationFailed::class, RestoreConsumedStaleMark::class);
        Event::listen(OperationFailed::class, SendOperationFailureNotification::class);
        Event::listen(OperationFailed::class, AnnounceTemplateImportFailure::class);
        Event::listen(TemplateImportCompleted::class, SendTemplateImportCompletedNotification::class);
        Event::listen(FormDraftDeployed::class, SendFormOperationCompletedNotification::class);
        Event::listen(FormPublished::class, SendFormOperationCompletedNotification::class);

        $this->registerRoutes();
        $this->scheduleExpirySweeper();
    }

    /**
     * Closes operations whose worker or dispatch was lost. Registered, and the key read, when the scheduler
     * is resolved, so nothing runs at boot. A host that schedules the command itself sets the key to false.
     */
    protected function scheduleExpirySweeper(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if (! config('odk-link.operations.close_expired_schedule', true)) {
                return;
            }

            $schedule->command(CloseExpiredOperationsCommand::class)
                ->everyMinute()
                ->withoutOverlapping();
        });
    }

    protected function registerRoutes(): void
    {
        if (! config('odk-link.routes.enabled', true)) {
            return;
        }

        if ($this->app instanceof CachesRoutes && $this->app->routesAreCached()) {
            return;
        }

        Route::prefix(config('odk-link.routes.prefix', 'odk-link'))
            ->middleware(config('odk-link.routes.middleware', ['web', 'auth']))
            ->group(__DIR__ . '/../routes/odk-link.php');
    }

    /**
     * After publishing and the optional migration: install the languages when the tables are there, then
     * report what the host still has to do. Nothing here fails the install, which runs before configuration.
     */
    protected function finishInstall(InstallCommand $command): void
    {
        if (HostConfiguration::problems() === [] && (new Models\Language)->getConnection()->getSchemaBuilder()->hasTable('odk_languages')) {
            $command->call('odk-link:install-languages');
        }

        $command->call('odk-link:check');
    }

    /**
     * The package's own commands. `odk-link:install` is registered by hasInstallCommand().
     *
     * @return list<class-string<Command>>
     */
    protected function getCommands(): array
    {
        return [
            InstallLanguagesCommand::class,
            CheckCommand::class,
            CloseExpiredOperationsCommand::class,
        ];
    }

    /**
     * Migration file names without the extension, in the order they must run.
     *
     * @return list<string>
     */
    protected function getMigrations(): array
    {
        return [
            '001_create_odk_languages_table',
            '002_create_odk_templates_table',
            '003_create_odk_template_revisions_table',
            '004_create_odk_modules_table',
            '005_create_odk_module_variants_table',
            '006_create_odk_choice_lists_table',
            '007_create_odk_choices_table',
            '008_create_odk_hidden_choices_table',
            '009_create_odk_entity_lists_table',
            '010_create_odk_template_attachments_table',
            '011_create_odk_survey_rows_table',
            '012_create_odk_owner_languages_table',
            '013_create_odk_texts_table',
            '014_create_odk_forms_table',
            '015_create_odk_form_modules_table',
            '016_create_odk_form_builds_table',
            '017_create_odk_projects_table',
            '018_create_odk_app_users_table',
            '019_create_odk_app_user_forms_table',
            '020_create_odk_operations_table',
            '021_create_odk_submissions_table',
            '022_create_odk_submission_attachments_table',
            '023_create_odk_data_tables_table',
            '024_create_odk_data_mappings_table',
            '025_create_odk_variables_table',
            '026_create_odk_records_table',
            '027_create_odk_entities_table',
            '028_add_odk_cyclic_references',
        ];
    }
}
