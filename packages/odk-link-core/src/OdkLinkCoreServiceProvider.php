<?php

namespace Stats4sd\OdkLink\Core;

use Illuminate\Console\Command;
use Spatie\LaravelPackageTools\Commands\InstallCommand;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Stats4sd\OdkLink\Core\Contracts\OperationNotifier;
use Stats4sd\OdkLink\Core\Contracts\RoleResolver;
use Stats4sd\OdkLink\Core\Contracts\SubmissionProcessor;
use Stats4sd\OdkLink\Core\Services\OdkLinkService;
use Stats4sd\OdkLink\Core\Support\ConfiguredContracts;
use Stats4sd\OdkLink\Core\Support\EmptyRoleResolver;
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
        return [];
    }
}
