<?php

namespace Stats4sd\OdkLink\Core;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Relations\Relation;
use Spatie\LaravelPackageTools\Commands\InstallCommand;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Stats4sd\OdkLink\Core\Contracts\OperationNotifier;
use Stats4sd\OdkLink\Core\Contracts\RoleResolver;
use Stats4sd\OdkLink\Core\Contracts\SubmissionProcessor;
use Stats4sd\OdkLink\Core\Services\OdkLinkService;
use Stats4sd\OdkLink\Core\Support\ConfiguredContracts;
use Stats4sd\OdkLink\Core\Support\EmptyRoleResolver;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Stats4sd\OdkLink\Core\Support\NullOperationNotifier;
use Stats4sd\OdkLink\Core\Support\NullSubmissionProcessor;

class OdkLinkCoreServiceProvider extends PackageServiceProvider
{
    public static string $name = 'odk-link';

    public function configurePackage(Package $package): void
    {
        $package->name(static::$name)
            ->hasConfigFile()
            ->hasCommands($this->getCommands())
            ->hasMigrations($this->getMigrations())
            ->hasInstallCommand(function (InstallCommand $command) {
                $command
                    ->publishConfigFile()
                    ->publishMigrations()
                    ->askToRunMigrations();
            });
    }

    public function registeringPackage(): void
    {
        foreach ([
            SubmissionProcessor::class => ['submission_processor', NullSubmissionProcessor::class],
            RoleResolver::class => ['role_resolver', EmptyRoleResolver::class],
            OperationNotifier::class => ['operation_notifier', NullOperationNotifier::class],
        ] as $contract => [$name, $default]) {
            $this->app->bind($contract, fn ($app) => $app->make(ConfiguredContracts::class)->resolve($app, $name, $contract, $default));
        }

        $this->app->singleton(OdkLinkService::class, fn () => new OdkLinkService(config('odk-link.odk.base_endpoint')));
    }

    /**
     * Merges the package's morph aliases into Eloquent's map. It never enforces or requires the map, so a
     * host's unmapped polymorphic models keep working, and host models are never added to it.
     */
    public function packageBooted(): void
    {
        Relation::morphMap(MorphAliases::MAP);
    }

    /**
     * The package's own commands. `odk-link:install` is registered by hasInstallCommand().
     *
     * @return list<class-string<Command>>
     */
    protected function getCommands(): array
    {
        return [];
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
