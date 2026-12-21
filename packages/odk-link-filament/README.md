# ODK Link for Filament

Filament 5 integration for ODK Link. It sits on top of the headless core, [`stats4sd/odk-link-core`](../odk-link-core/README.md), which owns the models, migrations, configuration, authorisation and the file download route. Requiring this package pulls in the core.

The admin screens are being rebuilt on the new schema (step 7 of the [Part C plan](../../docs/plans/2026-12-01-part-c-redesign.md)). Today the package ships the panel plugin with no resources, pages or widgets, the Filament notification adapter and the stylesheet. Installing it gives a host the wiring, not a UI.

## Installation

```bash
composer require stats4sd/odk-link-filament
```

Then follow the core's setup (host models, authoriser, private disk, migrations, languages) in the [core README](../odk-link-core/README.md) and run `php artisan odk-link:check`.

Register the plugin on the panel that will hold the ODK admin screens:

```php
use Stats4sd\OdkLink\Filament\OdkLinkAdmin;

$panel->plugin(OdkLinkAdmin::make());
```

## Authorisation

The plugin never decides access. Every screen and action asks the core's `AccessGate`, which asks the host's `OdkLinkAuthorizer`. The default authoriser denies everything.

Name your authoriser in `config/odk-link.php` (`contracts.authorizer`), or use the plugin option, which sets the same container binding for every caller of the core, including queue workers and the download route:

```php
$panel->plugin(OdkLinkAdmin::make()->authorizer(\App\OdkLink\MyAuthorizer::class));
```

Use one or the other. When both are set the plugin option wins, and `odk-link:check` validates only the config key. See "Authorisation" in the core README for the contract and the read-only admin pattern.

## Providers

Composer discovers `Stats4sd\OdkLink\Filament\OdkLinkFilamentServiceProvider`. It registers the core provider first, then binds `Support\FilamentOperationNotifier` (Filament database and broadcast notifications) as the default `OperationNotifier`, so the adapter wins regardless of package discovery order. An explicit class in `odk-link.contracts.operation_notifier` overrides it; leave that key `null` to keep the Filament notifier.

The provider also loads the `odk-link::` view namespace (no views ship yet) and registers the package stylesheet with Filament's asset manager under `stats4sd/odk-link-filament` (stylesheet id `odk-link-styles`). Run `php artisan filament:assets` after installing or upgrading.

## Naming

This package uses the `Stats4sd\OdkLink\Filament\` namespace and the `odk-link::` view namespace. Core classes live under `Stats4sd\OdkLink\Core\` and its configuration in `config/odk-link.php`. Upgrading from `stats4sd/filament-odk-link`: see the core's [UPGRADING.md](../odk-link-core/UPGRADING.md).

## Development

```bash
composer install
composer test      # Pest + Testbench on MySQL: adapters, provider boot, plugin registration, a fixture resource
composer analyse   # PHPStan / Larastan level 4
composer format    # Pint
npm install && npm run build   # rebuild resources/dist/odk-link.css
```

The suite needs the MySQL database `odk_link_filament_test`; see [CLAUDE.md](CLAUDE.md) for the connection variables.

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
