# ODK Link core

A headless Laravel package for managing ODK forms from a multi-owner application: questionnaire templates, one form per owner, deployment to ODK Central and the collected data. It has no UI dependency. The Filament admin UI lives in the companion package [`stats4sd/odk-link-filament`](../odk-link-filament/README.md), which requires this one.

**The package is being rebuilt and is not usable for collecting data yet.** What exists today is the foundation: the database schema, its Eloquent models and factories, the host contracts, start-up validation, authorisation, the language list, private file storage with an authorised download route, and the ODK Central session. Template import, form configuration, deployment, pulling submissions and exports are rebuilt milestone by milestone in the [Part C plan](../../docs/plans/2026-12-01-part-c-redesign.md). See "Not rebuilt yet" below.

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

2. Publish the config and name your authoriser in it (see "Authorisation"). Until you do, every request is denied:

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

   The 28 migrations create 27 tables, all prefixed `odk_`, with foreign keys to your owner and user tables. The published files must sort after the migrations that create those tables. A host that is not configured stops the first migration that needs a host table with a `HostNotConfigured` message listing every problem. Rolling back does not need the host configuration.

5. Install the languages. Nothing else needs seeding:

   ```bash
   php artisan odk-link:install-languages
   ```

6. Set the ODK Central account the platform acts as: `ODK_URL` (no trailing slash), `ODK_USERNAME`, `ODK_PASSWORD` and, optionally, `ODK_PLATFORM_PROJECT_ID`.

7. Check the result, and add the command to your deploy pipeline:

   ```bash
   php artisan odk-link:check
   ```

`php artisan odk-link:install` publishes the config and the package migrations, offers to migrate, installs the languages and runs the check in one step.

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

Four further contracts are resolved from the container through `config('odk-link.contracts.*')`. A `null` value selects the default:

| Contract | Config key | Default | Purpose |
| --- | --- | --- | --- |
| `Contracts\OdkLinkAuthorizer` | `contracts.authorizer` | `Authorization\DenyAllAuthorizer` | `allows(?PlatformUser $actor, AccessRequest $request): bool`: every access decision |
| `Contracts\SubmissionProcessor` | `contracts.submission_processor` | `NullSubmissionProcessor` | `process(SubmissionChange $change)`: host processing after a submission is stored, revised or removed. Not called yet |
| `Contracts\AdministratorResolver` | `contracts.administrators` | `NoAdministrators` | `administrators()`: the users told about failures that have no initiating user |
| `Contracts\OperationNotifier` | `contracts.operation_notifier` | `NullOperationNotifier`, or the Filament notifier when `odk-link-filament` is installed (leave the key `null`) | `send(OperationNotification $notification, Collection $recipients)` |

The package has no ambient "current owner". Panel access and tenant selection stay with the host.

## Authorisation

Nothing is allowed until the host grants it. Every action, job, screen and the download route asks `Authorization\AccessGate`:

```php
use Stats4sd\OdkLink\Core\Authorization\{Ability, Access, AccessGate, Actor};

app(AccessGate::class)->authorize(Actor::user($request->user()), Ability::FormsDeploy, Access::Change, $form);   // throws AccessDenied (403)
app(AccessGate::class)->allows(Actor::user($user), Ability::SubmissionsView, Access::View, $form);               // bool, for hiding a button
```

The gate decides in this order:

1. The owner is taken from the row (`ownerId()` on every package model), never from the caller. A caller that also names an owner which is not the row's gets `OwnerMismatch`. A named owner is used only when there is no row, or the row is shared and it is that owner's content on it that is touched.
2. A change to an owner whose `isActiveOwner()` is false throws `OwnerInactive` (`allows()` returns false). Views continue.
3. `Actor::system('reason')`, for scheduled and internal work, is allowed after those two checks. Never build it from request input.
4. Otherwise the host's authoriser answers.

`AccessDenied`, `OwnerMismatch` and `OwnerInactive` extend Laravel's `AuthorizationException`, so an uncaught one is a 403.

The nine abilities (`Authorization\Ability`): `templates.manage`, `templates.publish`, `choiceLists.manage`, `ownerChoices.manage`, `forms.deploy`, `forms.publish`, `texts.manage`, `entityLists.manage`, `submissions.view`. Each is asked with `Access::View` or `Access::Change`.

The authoriser receives an `AccessRequest` with the ability, the access, the owner whose content is touched (`null` means platform scope: shared rows and admin-only settings) and the row. The core asks again for every owner: an answer at platform scope is never reused for an owner's content.

```php
namespace App\OdkLink;

use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessRequest;
use Stats4sd\OdkLink\Core\Contracts\OdkLinkAuthorizer;
use Stats4sd\OdkLink\Core\Contracts\PlatformUser;

class Authorizer implements OdkLinkAuthorizer
{
    public function allows(?PlatformUser $actor, AccessRequest $request): bool
    {
        if (! $actor instanceof \App\Models\User) {
            return false;
        }

        if (! $request->isOwnerContent()) {
            return $actor->can($request->access === Access::View ? 'view odk platform' : 'manage odk platform');
        }

        // An admin may look at every owner's content. Changing it needs membership, or a grant given on purpose.
        $isMember = $actor->teams()->whereKey($request->owner->getKey())->exists();

        return match ($request->access) {
            Access::View => $actor->can('view odk platform') || $isMember,
            Access::Change => ($isMember && $actor->can('manage team forms')) || $actor->can('edit any team content'),
        };
    }
}
```

Name it in `config/odk-link.php`: `'authorizer' => \App\OdkLink\Authorizer::class`.

`Authorization\GateAuthorizer` is an opt-in alternative that asks Laravel's gate for `odk-link.{ability}` with the request as the argument; an undefined gate denies:

```php
Gate::define('odk-link.forms.deploy', fn (User $user, AccessRequest $request) => $request->isOwnerContent() && $user->belongsToTeam($request->owner));
```

It is not the default because a blanket `Gate::before()` for a super-admin role answers these abilities too, and would let that role change every owner's content without the host having decided so. Use it only if your `Gate::before()` is meant to reach that far.

## Start-up validation and `odk-link:check`

- `Host\HostConfiguration::problems()` checks the configuration without the database: the two host models, the four contract classes, the storage disk and removed config keys. Every problem has a stable code such as `owner_model.contract` or `storage.disk.public`; the full table is in [UPGRADING.md](UPGRADING.md#new-preconditions).
- Outside the console the provider throws `HostNotConfigured` at boot with the whole list, so the first web request of a misconfigured host names every missing piece. In the console nothing is thrown at boot, so `odk-link:install`, `vendor:publish` and `config:cache` work before configuration; package commands and migrations assert for themselves. Octane, queue workers and the scheduler boot in the console.
- `php artisan odk-link:check` prints those problems, then the ones that need the database and services: missing owner, user, media or `odk_` tables, no languages installed (errors), and missing Central settings, a `sync` queue and a public media-library default disk (warnings). It exits 1 on any error.
- An action whose precondition is missing at run time throws `Exceptions\MissingPrecondition` with the same code and message.

## Languages

`php artisan odk-link:install-languages` installs the 183 current ISO 639-1 languages from `resources/data/languages.php`, plus the regional tags in `config('odk-link.languages.additional')` (`'fr-SN' => 'French (Senegal)'`). Tags are stored in canonical case (`fr-SN`, `zh-Hant-TW`). Running it again inserts nothing and changes nothing; `--refresh-names` also resets names to the source list. It never deletes a language.

## Files

### Recommended host configuration

Give ODK Link a dedicated private disk. Add this entry to `disks` in `config/filesystems.php` and set `ODK_LINK_DISK=odk-link` in the host's `.env`.

```php
'odk-link' => [
    'driver' => 'local',
    'root' => storage_path('app/odk-link'),
    'visibility' => 'private',
    'serve' => false,
],
```

Keep the directory outside the web root and any other disk that serves files. Disabling Laravel's local temporary URLs keeps downloads behind the package's authorisation check, even if a user's permissions change. The reference app uses this setup by default.

### Downloads

- Every package file is stored on the one disk named by `config('odk-link.storage.disk')` (`ODK_LINK_DISK`, default `local`, which Laravel keeps in `storage/app/private`), never on the media library's default disk. A public disk is refused at start-up and again when a file is stored.
- The package never generates a public or temporary URL.
- `GET /odk-link/files/{uuid}` (route `odk-link.files.download`, prefix and middleware from `config('odk-link.routes')`, default `web` and `auth`) streams a file as an attachment after asking the gate for `Access::View`:

  | File of | Ability | Row the gate is asked about |
  | --- | --- | --- |
  | `TemplateRevision` (`workbook`), `TemplateAttachment` (`file`) | `templates.manage` | the template |
  | `FormBuild` (`workbook`, `attachments`) | `forms.deploy` | the form |
  | `SubmissionAttachment` (`file`) | `submissions.view` | the form |
  | `Operation` (`input`) | the operation type's ability | the operation's subject |

  Media of any other model, including your own models' media, is a 404. A guest is refused by the controller as well as by the middleware.
- The `auth` middleware needs to know where guests go: a route named `login`, or `$middleware->redirectGuestsTo(...)` in `bootstrap/app.php`.
- With `routes.enabled` set to `false`, call `Actions\DownloadFile::handle(Actor $by, Media $media)` from your own controller. It applies the same check and returns the same response.

## What is in the package today

- **Schema and models.** 27 models in `Stats4sd\OdkLink\Core\Models`, with factories in `Stats4sd\OdkLink\Core\Database\Factories`. They work with Eloquent's default mass-assignment guard; do not call `Model::unguard()` globally.
- **Shared and owned rows.** Templates, data tables and entity lists with no owner are shared with every owner; with an owner they are private to it (`Template::visibleTo($owner)`). A row's owner cannot be changed after it is created.
- **Morph aliases.** Polymorphic columns store stable aliases such as `odk_form`, merged into Eloquent's morph map. The package never enforces a morph map and never maps your models.
- **ODK Central session.** `Services\OdkLinkService` authenticates the platform account and creates, renames and archives Central projects.

## Not rebuilt yet

Tracked in the [Part C plan](../../docs/plans/2026-12-01-part-c-redesign.md):

- Long-running operations, failure notifications and deletion safeguards.
- Template import, per-owner form configuration, translation, deployment and publishing to ODK Central.
- App users, entity lists, pulling submissions, data tables and exports.
- Any action that uses the gate: today only the file download does.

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
