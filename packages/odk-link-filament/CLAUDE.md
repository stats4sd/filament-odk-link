# CLAUDE.md

Project working patterns come from the root [CLAUDE.md](../../CLAUDE.md). The headless core this package builds on is described in [../odk-link-core/CLAUDE.md](../odk-link-core/CLAUDE.md).

## What lives here

The Filament UI for ODK Link. Part C milestone C2a removed every resource, widget, form component and view bound to the old schema; the runtime UI is rebuilt in step 7 of the [Part C plan](../../docs/plans/2026-12-01-part-c-redesign.md).

- `src/OdkLinkAdmin.php`: the panel plugin. Registers explicit lists of resources, pages and widgets (`getResources()`, `getPages()`, `getWidgets()`), all empty for now. No directory discovery. `->authorizer(Class::class)` binds the core's `OdkLinkAuthorizer` in the container (the same binding as `odk-link.contracts.authorizer`); the plugin never decides access itself, and UI code must ask the core's `Authorization\AccessGate`.
- `src/OdkLinkFilamentServiceProvider.php`: registers `OdkLinkCoreServiceProvider` first, then binds `Support\FilamentOperationNotifier` over core's null default. Loads the `odk-link::` view namespace and the CSS asset.
- `src/Support/FilamentOperationNotifier.php`: escapes a plain-string title and body, because the core's failure notifications contain labels written by users and Filament renders both as HTML. Pass an `HtmlString` body for markup.
- `src/Support/ReportsRefusedDeletes.php`: registered by the provider with `DeleteAction::configureUsing()`. A stock `DeleteAction` on a guarded core model reports the core's `DeletionRefused` (or a foreign key refusal on a core model) as the action's failure notification instead of a 500. An action that sets its own `using()` must catch `DeletionRefused` itself. `DeleteBulkAction` needs nothing: Filament already counts a record that throws as a failure. Covered by `tests/Feature/Deletion/FilamentDeleteActionTest.php` on the test-only `tests/Fixtures/Templates/TemplateResource`.
- `src/Testing/`: Livewire `Testable` mixin.
- `resources/views/` (empty, kept for the namespace), `resources/css/index.css`, `resources/dist/odk-link.css` (built with `npm run build`).

## Namespaces

This package maps `Stats4sd\OdkLink\Filament\` to `src/`; the core maps `Stats4sd\OdkLink\Core\`. The pre-rename prefix `Stats4sd\FilamentOdkLink\` is forbidden by `tests/Architecture/ShippingBoundary.php`.

## Commands

Run inside this directory, or from the repo root with the `:filament` script variants.

```bash
composer test      # Pest + Testbench
composer analyse   # PHPStan / Larastan level 4; new errors must be fixed, not baselined
composer format    # Pint
```

The suite runs on MySQL with foreign keys enforced. The connection comes from `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD`; `phpunit.xml.dist` declares the defaults (`root` with no password on `127.0.0.1:3306`, database `odk_link_filament_test`, which must exist). Override them from the process environment or a local, git-ignored `phpunit.xml`. `RefreshDatabase` migrates once and wraps each test in a transaction; register migration paths in `TestCase::defineDatabaseMigrations()` with `load_migration_paths()`, not `loadMigrationsFrom()`, which rolls back after every test.

Core is installed by path (`vendor/stats4sd/odk-link-core` is a symlink to `../odk-link-core`). After changing the core's `composer.json`, run `composer update stats4sd/odk-link-core` here and commit the lock.

Tests load core migrations from the symlinked vendor path; PHPStan reads the same path for model properties.
