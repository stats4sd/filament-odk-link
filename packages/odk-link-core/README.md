# ODK Link core

A headless Laravel package for managing ODK forms from a multi-owner application: questionnaire templates, one form per owner, deployment to ODK Central and the collected data. It has no UI dependency. The Filament admin UI lives in the companion package [`stats4sd/odk-link-filament`](../odk-link-filament/README.md), which requires this one.

**The package is being rebuilt and is not usable for collecting data yet.** What exists today is the foundation: the database schema, its Eloquent models and factories, the host contracts and the ODK Central session. Template import, form configuration, deployment, pulling submissions and exports are rebuilt milestone by milestone in the [Part C plan](../../docs/plans/2026-12-01-part-c-redesign.md). See "Not rebuilt yet" below.

## Requirements

- PHP 8.4, Laravel 13.
- **MySQL 8.0.16 or later.** The schema uses stored generated columns, `utf8mb4_bin` identifier columns and an enforced check constraint. SQLite and PostgreSQL are not supported.
- An owner model (for example `Team`) and a user model whose primary keys are **unsigned big integers** (Laravel's `$table->id()`). UUID and ULID keys are not supported: owner key 0 is reserved for rows shared with every owner.
- [spatie/laravel-medialibrary](https://spatie.be/docs/laravel-medialibrary) 11 with its own `media` table migrated. The package does not ship that migration.
- [Laravel Excel](https://docs.laravel-excel.com) 4.x. If your app requires `maatwebsite/excel` directly, it must allow `^4.0`.

## Installation

```bash
composer require stats4sd/odk-link-core
```

1. Implement the two host contracts on your owner and user models (next section) and name the classes in `.env`:

   ```
   ODK_FORM_OWNER_MODEL="App\Models\Team"
   ODK_USER_MODEL="App\Models\User"
   ```

2. Publish the config if you need to change a contract binding:

   ```bash
   php artisan vendor:publish --tag="odk-link-config"
   ```

3. Publish the media library's migration, unless your app already has a `media` table:

   ```bash
   php artisan vendor:publish --tag="medialibrary-migrations"
   ```

4. Publish and run the package migrations:

   ```bash
   php artisan vendor:publish --tag="odk-link-migrations"
   php artisan migrate
   ```

   The 28 migrations create 27 tables, all prefixed `odk_`, with foreign keys to your owner and user tables. The published files must sort after the migrations that create those tables. A missing or unusable host model stops the first migration that needs it with a `HostNotConfigured` message naming the config key, the class, the table or the key column. Rolling back does not need the host configuration.

5. Set the ODK Central account the platform acts as: `ODK_URL`, `ODK_USERNAME`, `ODK_PASSWORD`, `ODK_PLATFORM_PROJECT_ID`.

`php artisan odk-link:install` publishes the config and the package migrations in one step.

Upgrading from `stats4sd/filament-odk-link` or from a pre-rebuild version needs a fresh database; see [UPGRADING.md](UPGRADING.md).

## Host contracts

The package ships neither the owner nor the user model. No package trait is needed on either.

```php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Models\Template;

class Team extends Model implements FormOwner
{
    /** False once the owner must no longer change, deploy or be polled. */
    public function isActiveOwner(): bool
    {
        return true;
    }

    /** Whether a newly available template should become a form for this owner. */
    public function receivesTemplate(Template $template): bool
    {
        return true;
    }

    /** The name shown in notifications and on admin screens. */
    public function ownerName(): string
    {
        return $this->name;
    }
}
```

```php
namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Stats4sd\OdkLink\Core\Contracts\PlatformUser;

class User extends Authenticatable implements PlatformUser
{
    use Notifiable;
}
```

Three further contracts are resolved from the container through `config('odk-link.contracts.*')`. Each has a default that does nothing, and nothing in the package calls them yet:

| Contract | Config key | Default | Purpose |
| --- | --- | --- | --- |
| `Contracts\SubmissionProcessor` | `contracts.submission_processor` | `NullSubmissionProcessor` | `process(SubmissionChange $change)`: host processing after a submission is stored, revised or removed |
| `Contracts\RoleResolver` | `contracts.role_resolver` | `EmptyRoleResolver` | `notificationRecipients()`: the users who receive operational notifications |
| `Contracts\OperationNotifier` | `contracts.operation_notifier` | `NullOperationNotifier`, or the Filament notifier when `odk-link-filament` is installed | `send(OperationNotification $notification, Collection $recipients)` |

The package has no ambient "current owner" and makes no authorisation decision yet. Policies, panel access and tenant selection stay with the host.

## What is in the package today

- **Schema and models.** 27 models in `Stats4sd\OdkLink\Core\Models`, with factories in `Stats4sd\OdkLink\Core\Database\Factories`. They work with Eloquent's default mass-assignment guard; do not call `Model::unguard()` globally.
- **Shared and owned rows.** Templates, data tables and entity lists with no owner are shared with every owner; with an owner they are private to it (`Template::visibleTo($owner)`). A row's owner cannot be changed after it is created.
- **Morph aliases.** Polymorphic columns store stable aliases such as `odk_form`, merged into Eloquent's morph map. The package never enforces a morph map and never maps your models.
- **Files** attached to package models are stored on the `local` disk, not the media library's default disk.
- **ODK Central session.** `Services\OdkLinkService` authenticates the platform account and creates, renames and archives Central projects.

## Not rebuilt yet

Tracked in the [Part C plan](../../docs/plans/2026-12-01-part-c-redesign.md):

- Start-up validation of the host configuration, authorisation, the language list, the private file disk setting and file downloads.
- Long-running operations, failure notifications and deletion safeguards.
- Template import, per-owner form configuration, translation, deployment and publishing to ODK Central.
- App users, entity lists, pulling submissions, data tables and exports.
- Console commands other than `odk-link:install`, and all routes.

## Testing

```bash
composer test      # Pest, on MySQL: database odk_link_core_test must exist
composer analyse   # PHPStan
composer format    # Pint
```

The connection comes from `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD`; `phpunit.xml.dist` holds the defaults.

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Credits

- [Stats4SD](https://github.com/stats4sd)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
