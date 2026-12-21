<?php

namespace Stats4sd\OdkLink\Filament;

use Filament\Support\Assets\Css;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Support\ServiceProvider;
use Livewire\Features\SupportTesting\Testable;
use Stats4sd\OdkLink\Core\Contracts\OperationNotifier;
use Stats4sd\OdkLink\Core\OdkLinkCoreServiceProvider;
use Stats4sd\OdkLink\Core\Support\ConfiguredContracts;
use Stats4sd\OdkLink\Filament\Support\FilamentOperationNotifier;
use Stats4sd\OdkLink\Filament\Support\ReportsRefusedDeletes;
use Stats4sd\OdkLink\Filament\Testing\TestsFilamentOdkLink;

class OdkLinkFilamentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Registering core here, ahead of the adapter binding, guarantees the adapter
        // overrides core's null default regardless of package discovery order.
        $this->app->register(OdkLinkCoreServiceProvider::class);

        $this->app->bind(OperationNotifier::class, fn ($app) => $app->make(ConfiguredContracts::class)->resolve($app, 'operation_notifier', OperationNotifier::class, FilamentOperationNotifier::class));
    }

    public function boot(): void
    {
        $views = __DIR__ . '/../resources/views';
        $this->loadViewsFrom($views, 'odk-link');

        if ($this->app->runningInConsole()) {
            $this->publishes([$views => resource_path('views/vendor/odk-link')], 'odk-link-views');
        }

        FilamentAsset::register([
            Css::make('odk-link-styles', __DIR__ . '/../resources/dist/odk-link.css'),
        ], 'stats4sd/odk-link-filament');

        ReportsRefusedDeletes::register();

        Testable::mixin(new TestsFilamentOdkLink);
    }
}
