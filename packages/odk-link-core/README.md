# ODK Link core

A headless Laravel package for managing ODK forms from a multi-owner application: questionnaire templates, one form per owner, deployment to ODK Central and the collected data. It has no UI dependency. The Filament admin UI lives in the companion package [`stats4sd/odk-link-filament`](../odk-link-filament/README.md), which requires this one.

**The package is being rebuilt and is not usable for collecting data yet.** What exists today is the foundation: the database schema, its Eloquent models and factories, the host contracts, start-up validation, authorisation, the language list, private file storage with an authorised download route, the ODK Central session, template import, distributing a template to owners as forms, and an owner's choices about its form (modules, replacements, its own modules and questions, choices, languages, wording) with form resolution and validation, and deploying a form to ODK Central as a draft and publishing it. The package's own tests use a recorded fake of ODK Central; projects, the workbook check, app users, deploying, publishing and deleting a form have also been run against a real ODK Central v2026.3.1 from the reference app. The translation file, entity lists, pulling submissions and exports are rebuilt milestone by milestone in the [Part C plan](../../docs/plans/2026-12-01-part-c-redesign.md). See "Not rebuilt yet" below.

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

Five further contracts are resolved from the container through `config('odk-link.contracts.*')`. A `null` value selects the default:

| Contract | Config key | Default | Purpose |
| --- | --- | --- | --- |
| `Contracts\OdkLinkAuthorizer` | `contracts.authorizer` | `Authorization\DenyAllAuthorizer` | `allows(?PlatformUser $actor, AccessRequest $request): bool`: every access decision |
| `Contracts\SubmissionProcessor` | `contracts.submission_processor` | `NullSubmissionProcessor` | `process(SubmissionChange $change)`: host processing after a submission is stored, revised or removed. Not called yet |
| `Contracts\AdministratorResolver` | `contracts.administrators` | `NoAdministrators` | `administrators()`: the users told about failures that have no initiating user |
| `Contracts\OperationNotifier` | `contracts.operation_notifier` | `NullOperationNotifier`, or the Filament notifier when `odk-link-filament` is installed (leave the key `null`) | `send(OperationNotification $notification, Collection $recipients)` |
| `Contracts\ChoiceListCsvProvider` | `contracts.choice_list_csv` | `Forms\Build\DefaultChoiceListCsv` | `csvFor(ChoiceListCsvRequest $request): ?ChoiceListCsv`: the table of a CSV attachment that comes from a choice list. See "Building a form" |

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

The core checks each `Authorization\Ability` with `Access::View` or `Access::Change`. The table shows change checks unless marked otherwise. Operation mappings apply to starts and retries even if the corresponding workflow is still planned.

| Ability | Action or operation | Scope |
| --- | --- | --- |
| `templates.manage` | `CreateTemplate`, `InspectTemplateWorkbook`, `ImportTemplate`, `SetModuleSettings`, template import operation, workbook and attachment downloads (View) | Platform for a shared template, owner for a private one |
| `templates.delete` | `DeleteTemplate` | Platform for a shared template, owner for a private one |
| `templates.publish` | `DistributeTemplate`, `WithdrawTemplate` | Platform for a shared template, owner for a private one |
| `choiceLists.manage` | `SetChoiceListSettings` | Template scope |
| `ownerChoices.manage` | Team choices and hidden choices (planned) | Owner |
| `forms.manage` | `CreateForm`, `SyncFormWithTemplate`, module selection, replacements, questions and language selection (C4) | Owner |
| `forms.delete` | `DeleteForm` | Owner |
| `forms.deploy` | `EnsureProject` for an owner, `DeployDraft`, `DeployOwnerDrafts`, each form of `DeployTemplateDrafts`, and `DownloadBuildFile` and `ReadDraftCredential` (View) | Owner |
| `forms.publish` | `PublishForm` | Owner |
| `appUsers.manage` | `EnsureAppUser`, `CreateEnumeratorAppUser`, `SetAppUserForms`, `RevokeAppUser`, `ReadAppUserCredential` (View) | Owner |
| `owners.archive` | Start an archive operation | Platform |
| `texts.manage` | Translation import operation | Form owner |
| `entityLists.manage` | Entity list sync operation | List scope |
| `submissions.view` | Pull operation (Change) and submission attachment downloads (View) | Owner |

Operation input downloads use the operation type's ability with `Access::View` on its subject. Hosts can grant management without deletion by checking the requested ability separately for each action.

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
- `php artisan odk-link:check` prints those problems, then the ones that need the database and services: missing owner, user, media or `odk_` tables, no languages installed (errors), and missing Central settings, a `sync` queue, a queue connection whose `retry_after` is too low or cannot be read, and a public media-library default disk (warnings). It exits 1 on any error.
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

## Operations

Every long-running piece of work (a template import, a deploy, a pull) is one row in `odk_operations`, started, claimed and finished through `Operations\Operations`. The row is the lock, the progress report and the history.

```php
$operation = app(Operations::class)->start(
    OperationType::TemplateImport,
    $template,
    Actor::user($request->user()),
    job: fn (Operation $operation) => new ImportTemplate($operation->id),
);
```

- **One run at a time.** A subject has at most one content run (import, deploy, publish, translation import, archive) and one pull or sync at a time. A second start throws `Exceptions\OperationAlreadyRunning`; `Exceptions\OwnerArchiving` is thrown while the owner is being archived. Neither is an authorisation failure: show the user the matching sentence from `odk-link::operations.refusals.*`.
- **Authorised.** `start()` asks the gate for the type's ability with `Access::Change` before it writes.
- **Dispatched after commit.** The job is dispatched once the row is committed. If dispatching throws, the run is closed as `dispatch_failed` and `Exceptions\OperationDispatchFailed` is thrown, so nothing stays queued for ever.
- **Jobs extend `Operations\OperationJob`.** They run once (`$tries = 1`), claim the run before working, re-check that the subject exists and the owner is active, and turn anything thrown into a failed run with a safe code. A job that finds its run taken over stops with `Exceptions\OperationSuperseded` and writes nothing.
- **Timeouts.** A run that waits longer than `operations.queued_timeout` (900 seconds) for a worker, or goes `operations.running_timeout` (600 seconds) without a checkpoint, is closed as `timed_out`, by the next start on the same subject or by `php artisan odk-link:close-expired-operations`. The package schedules that command every minute when `operations.close_expired_schedule` is true, so **the application scheduler must run** (`php artisan schedule:work`, or cron with `schedule:run`).
- **Queue.** `operations.connection` and `operations.queue` (`ODK_LINK_QUEUE_CONNECTION`, `ODK_LINK_QUEUE`) select where operation jobs go; null uses the application's defaults. A worker must be running.
- **`retry_after`.** An operation job may run for nine tenths of `running_timeout`, 540 seconds by default. The queue connection's `retry_after` (in `config/queue.php`; Laravel's default is 90) must be above that, for example 660. If it is not, the queue hands the running job to a second worker, fails that second delivery because the job has one try, and the run is closed as failed while its first worker is still working. Nothing is corrupted (the closed run's writes roll back) but the work is lost. `odk-link:check` warns with `queue.retry_after` when the connection's value is too low, and with `queue.retry_after_unknown` for a connection that has no such setting, such as SQS, where the queue's visibility timeout plays that part and must be checked by hand.

### Failures and notifications

A failed run stores a code (`timed_out`, `dispatch_failed`, `unexpected`, `owner_inactive`, `subject_missing`, or one a feature defines) and a redacted technical detail in `errors`, and dispatches `Events\OperationFailed` after commit. The event carries ids and scalars only.

The package listens to it and notifies through your `OperationNotifier`: the user who requested the run, or the `AdministratorResolver`'s administrators when there is none; a template import failure goes to both. The message is a translated sentence from `odk-link::operations.failures.{code}` (publish with `--tag=odk-link-translations` to change it) plus the item, owner and operation number. It never contains an exception message, a class name or a path.

`Support\OperationNotification` now carries `operationId`, `subjectLabel` and `ownerName`. The labels are text a user wrote: escape them if your notifier renders HTML.

The same cause (same subject, type and code) notifies once, then stays quiet until that subject succeeds again or `notifications.repeat_after` minutes (1440) have passed. Technical details go to the log, with the Central credentials, tokens, SQL and the application path removed by `Operations\Redactor`.

## Deleting

No delete removes content somebody depends on.

- `Template`, `Form`, `TemplateRevision`, `Module`, `ModuleVariant`, `ChoiceList`, `Choice`, `Language`, `DataTable`, `Variable`, `EntityList`, `FormBuild` and `Project` refuse `delete()` with `Exceptions\DeletionRefused` when something blocks it: a template with forms or owner content, a form with submissions, a revision that is current or has builds, a list in use, and so on. The exception's message is safe to show and `$exception->impact` says what blocks.
- `$model->deletionImpact()` returns the same `Deletion\DeletionImpact` without deleting: `canDelete()`, `blockers` (code, count, owners), `removes` (kind, count) and `toArray()` for a confirmation screen.
- Use the actions to delete a row together with what belongs to it: `Actions\DeleteTemplate::handle(Actor $by, Template $template)` (`templates.delete`) and `Actions\DeleteForm::handle(Actor $by, Form $form)` (`forms.delete`). Both ask the gate for `Access::Change`, run in one transaction, remove the stored files after commit and return the impact.
- A query-builder or raw delete bypasses the model guard. The foreign keys still restrict it.
- **Your owner model.** The owner columns are `RESTRICT` foreign keys, so the database already refuses to delete an owner that has ODK Link rows, with a query exception. Add `use Stats4sd\OdkLink\Core\Deletion\GuardsOwnerDeletion;` to the owner model to refuse earlier with a `DeletionRefused` that names the reason. It also refuses a soft delete. Removing an owner's data is the archive operation, not a delete.

## What is in the package today

- **Operations and deletion safeguards.** See above. A template import, a deploy and a publish each run as one operation.
- **Template import.** `Actions\CreateTemplate` creates an empty template, `Actions\InspectTemplateWorkbook` reports every problem in a workbook without storing anything, and `Actions\ImportTemplate` stores a workbook as a revision and applies it in one queued job. See "Templates and imports".
- **Distribution and forms.** `Actions\DistributeTemplate` and `Actions\CreateForm` give owners a form of a template, `Actions\SetModuleSettings` and `Actions\SetChoiceListSettings` hold what an administrator decides about a module and a list, `Actions\WithdrawTemplate` stops new forms, and every import keeps the forms in step with the template. See "Distributing a template and creating forms".

- **Schema and models.** 27 models in `Stats4sd\OdkLink\Core\Models`, with factories in `Stats4sd\OdkLink\Core\Database\Factories`. They work with Eloquent's default mass-assignment guard; do not call `Model::unguard()` globally.
- **Shared and owned rows.** Templates, data tables and entity lists with no owner are shared with every owner; with an owner they are private to it (`Template::visibleTo($owner)`). A row's owner cannot be changed after it is created.
- **Morph aliases.** Polymorphic columns store stable aliases such as `odk_form`, merged into Eloquent's morph map. The package never enforces a morph map and never maps your models.
- **ODK Central client and projects.** `Central\CentralClient` signs in with the platform account and makes every request, with timeouts, bounded retries of reads and a typed failure. `Actions\EnsureProject` gives an owner, or the platform, its project on ODK Central. See "ODK Central".
- **App users and form access.** `Actions\EnsureAppUser` gives an owner its shared app user, `CreateEnumeratorAppUser` makes one for an enumerator limited to named forms, `SetAppUserForms` changes those forms, `RevokeAppUser` ends one and `ReadAppUserCredential` returns what a device needs. See "ODK Central".
- **Builds.** A form can be recorded as an immutable build with its XLSForm workbook and the files it carries, and `Forms\FormState` says where a form stands. See "Building a form".
- **Deploy and publish.** `Actions\DeployDraft` sends a form to its owner's project on ODK Central as a draft, `PublishForm` makes the draft the live version and grants the owner's app users access, `DeployOwnerDrafts` and `DeployTemplateDrafts` start a deploy for many forms, and `ReadDraftCredential` returns what a device needs to test a draft. See "Deploying and publishing".

## Not rebuilt yet

Tracked in the [Part C plan](../../docs/plans/2026-12-01-part-c-redesign.md):

- The translation file round trip (C7).
- Entity lists (C8), so a form whose questions read one cannot be built yet. Pulling submissions, closing a form and archiving an owner (C9). Exports (C10).
- What a running ODK Central cannot show: a stopped or slow server, a lost answer and a worker killed between two requests are proved against a fake of ODK Central's API only. Deploy, publish, projects and app users also pass against a real ODK Central v2026.3.1 (the reference app's `tests/Central`).
- Most actions that use the gate: the table under "Authorisation" lists the ones that exist.

## ODK Central

The package talks to one ODK Central server with one account: `ODK_URL`, `ODK_USERNAME` and `ODK_PASSWORD`. The account must be able to create projects, or be given `ODK_PLATFORM_PROJECT_ID` and manage that project and each owner's.

| Key | Default | Purpose |
| --- | --- | --- |
| `odk.platform_project_id` (`ODK_PLATFORM_PROJECT_ID`) | none | An existing project to use as the platform's own, where workbooks are checked. Without it one is created, named `{prefix} - template checks` |
| `odk.project_prefix` (`ODK_PROJECT_PREFIX`) | `app.name` | Starts the name of every project the package creates: `{prefix} - {owner name}` |
| `odk.shared_app_user_name` | `Shared access` | The display name of an owner's shared app user. ODK Central records it as the submitter of what is sent with that credential |
| `odk.http.connect_timeout`, `timeout`, `upload_timeout` | 5, 30, 120 seconds | Limits of every request. `upload_timeout` and `get_attempts x timeout` must each be below half of `operations.running_timeout` |
| `odk.http.get_attempts` | 3 | How often a read is sent when ODK Central does not answer. A write is never repeated |

**An import needs ODK Central.** Every workbook is converted by ODK Central before it is imported, on a draft-only form in the platform's project that is never published. While ODK Central is not configured or does not answer, an import fails with `central_check_unavailable` and the template is unchanged. `InspectTemplateWorkbook` runs the local checks only and needs no ODK Central.

**Projects.** `Actions\EnsureProject::handle($actor, $owner)` returns the owner's `Project`, creating it on ODK Central the first time (`forms.deploy` at the owner's scope; without an owner it is the platform's project and needs `templates.manage` at platform scope). Creating an owner calls nothing. Asking again, or again after a failure, never makes a second project: a project that ODK Central created and the platform did not record is recognised by the last line of its description, so leave that line in place. A project that was recorded and is gone from ODK Central is refused (`project_missing_on_central`), never recreated. Projects are not renamed when an owner is.

**App users.** An app user is ODK Central's credential for a device. There are two kinds, and both reach a form only through an assignment of the `app-user` role on that form: the package never gives an app user a role on a project.

| Action | What it does |
| --- | --- |
| `EnsureAppUser::handle($actor, $owner)` | Returns the owner's one shared app user, creating it (and the owner's project) the first time. It reaches every published form of the owner, forms made later included. One that was revoked on ODK Central by hand is replaced |
| `CreateEnumeratorAppUser::handle($actor, $owner, $displayName, $forms = [])` | Makes an app user for one enumerator, limited to the forms named. The display name is trimmed, holds 1 to 255 characters and is unique among the live app users of the owner's project |
| `SetAppUserForms::handle($actor, $appUser, $forms)` | Sets an enumerator's forms to exactly the list. A form taken away is unassigned on ODK Central before it is forgotten here |
| `RevokeAppUser::handle($actor, $appUser)` | Deletes the app user on ODK Central, which refuses its token at once, then stamps the row, clears its token and removes its forms |
| `ReadAppUserCredential::handle($actor, $appUser)` | Returns a `Central\AppUserCredential`: `serverUrl()`, `collectSettings()` and `qrPayload()` for ODK Collect. `appUsers.manage` with `Access::View` is enough |

- Each is an "ensure": calling it again after a failure finishes the work and never makes a second app user. An app user that ODK Central made and the platform did not record is found again by its display name.
- A form is assigned on ODK Central only once it is published. Until then the rows of `odk_app_user_forms` record what is wanted; `Central\FormAccess::sync($form)` makes ODK Central agree, and the publish of C6 calls it.
- The token is stored encrypted, hidden from the model's array and JSON, and never logged. `ReadAppUserCredential` is the only way it leaves the model, and `AppUserCredential` has no array, JSON or string form: show `serverUrl()` or draw a QR code from `qrPayload()` (JSON, zlib-compressed, base64) and store neither.
- A request a user can cause to be refused throws `Exceptions\AppUserRefused` with `reason()`: `display_name_invalid`, `display_name_taken`, `shared_has_every_form`, `revoked` or `not_available`. The sentences are under `odk-link::access.refusals`.

**Failures.** A failed request throws `Exceptions\CentralRequestFailed`, which carries a `Central\CentralFailure` (`central_unreachable`, `central_unavailable`, `central_authentication_failed`, `central_forbidden`, `central_not_found`, `central_conflict`, `central_rejected`, `central_unexpected_response`), ODK Central's own status, code and message, and `outcomeUnknown` for a write that may have happened. `Exceptions\ProvisioningRefused` carries `project_missing_on_central`, `project_archived` or `provisioning_busy`. Each code has a sentence under `odk-link::operations.failures`. Neither the exception nor the one log line per failure holds the password, a session token or an app-user token.

`odk-link:check` signs in with the configured account and reads the configured platform project: `central.sign_in` is a warning, `central.platform_project` and `central.http_timeouts` are errors.

## Templates and imports

Milestone C3 rebuilds the template import in three steps. Two are in the package: reading a workbook and saying what is wrong with it, and storing it. Distribution and forms follow.

### Inspecting a workbook

```php
use Stats4sd\OdkLink\Core\Actions\InspectTemplateWorkbook;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookUpload;

$inspection = app(InspectTemplateWorkbook::class)->handle(
    Actor::user($request->user()),
    WorkbookUpload::fromUploadedFile($request->file('workbook')),
    $template,   // optional: the template the workbook is for
);

$inspection->importable;   // false when any issue is an error
$inspection->issues;       // list of WorkbookIssue, in sheet and row order
$inspection->summary;      // modules, languages, questions, choice lists, choices, repeats, attachments, default language
$inspection->checksum;     // SHA-256 of the file
```

It asks the gate for `templates.manage` with `Access::Change` (on the template when one is given, else at the named owner's scope or the platform's), reads the installed languages, and writes nothing: no row, no file, no request to ODK Central. It throws `Exceptions\InvalidWorkbookUpload` before reading a file that is missing, not named `.xlsx`, empty or larger than `import.max_file_kilobytes` (`reason()` is `missing`, `not_xlsx`, `empty` or `too_large`; the message is safe to show), and `MissingPrecondition` when no language is installed. Any other bad file is an issue in the result, never an exception.

A `WorkbookIssue` has a `code`, a `severity` (`error` or `warning`), a `source` (`local`, or `central` for ODK Central's own check from the next step on), the `sheet`, first `row` and `column` it is about, and `params`. `message()` gives the sentence from `odk-link::import.issues.{code}`. The parameters hold text typed by the workbook's author, so escape the sentence when you show it as HTML. `toArray()` and `WorkbookIssue::fromArray()` store and restore one.

### Workbook rules

| Rule | Detail |
| --- | --- |
| File | `.xlsx` only, at most `import.max_file_kilobytes` (10240), at most `import.max_rows` (20000) rows in `survey` and `choices` together. A password-protected workbook and an `.xls` are refused |
| Sheets | `survey` is required. `choices` and `settings` are read when present. Names are matched exactly, in lower case. `entities` is not imported yet (warning). Any other sheet is ignored |
| Headers | Row 1, kept as typed and matched without regard to case or outer spaces. A column the platform does not know (`bind::odk:length`, `body::accuracyThreshold`) is kept under its exact header |
| Modules | The survey sheet needs a `module` column and a key on every row, closing rows included. A module's rows are together, and a group or repeat is closed in the module that opens it |
| Names | Unique in the whole workbook, case-sensitively, groups and repeats included. Letters, digits, `_`, `-` and `.`, starting with a letter or `_`. A name is never rewritten: one that does not fit is refused |
| Languages | Written `Name (tag)`, as in `label::French - Senegal (fr-SN)`, and the tag must be installed (`odk-link:install-languages`). `fr` and `fr-SN` are two languages. A text column with no language belongs to `settings.default_language` |
| Values | A cell is read as typed: `0` is a value, a formula is imported as its text (with a warning) and never calculated. A date-formatted cell arrives as Excel's serial number, so write dates as text |
| Selects | `or_other` is refused: add an "other" choice and a follow-up question. A list a question names must be in the `choices` sheet |
| Cascades | One choice name may be used twice in a list when the rows differ in a column that the question's `choice_filter` names (`region=${region}`) |
| Ignored | `localisable_module` on the survey sheet and `localisable` on the choices sheet (warning): these are settings an administrator makes on the platform |

Errors stop an import; warnings do not. The codes:

| Errors | Warnings |
| --- | --- |
| `file_unreadable`, `too_many_rows`, `sheet_missing`, `sheet_empty` | `sheet_ignored`, `settings_sheet_missing` |
| `column_missing`, `column_duplicate` | `column_without_header`, `column_ignored`, `formula_cell` |
| `language_unknown`, `language_header_malformed`, `language_unspecified`, `duplicate_text_column`, `default_language_unknown` | `label_missing_in_language` |
| `module_missing`, `module_not_contiguous`, `structure_crosses_module`, `unclosed_begin`, `unbalanced_end`, `mismatched_end` | |
| `type_missing`, `name_missing`, `name_invalid`, `value_too_long`, `duplicate_question_name` | `label_missing` |
| `or_other_unsupported`, `select_without_list`, `choice_list_missing`, `file_name_missing` | `unused_choice_list` |
| `choice_list_name_missing`, `choice_name_missing`, `duplicate_choice` | `choice_label_missing` |

A workbook with no `settings` sheet is accepted with a warning, so that a replacement can keep the stored settings.

### Creating a template and importing a workbook

```php
use Stats4sd\OdkLink\Core\Actions\CreateTemplate;
use Stats4sd\OdkLink\Core\Actions\ImportTemplate;

$template = app(CreateTemplate::class)->handle($actor, 'Household survey');          // shared with every owner
$template = app(CreateTemplate::class)->handle($actor, 'Household survey', $team);   // private to one owner

$operation = app(ImportTemplate::class)->handle($actor, $template, WorkbookUpload::fromUploadedFile($file));
```

Both ask the gate for `templates.manage` with `Access::Change`. A new template is empty; its title is free text and need not be unique, and its ODK Central form id is generated (`tpl_` and a ULID), never taken from the title or from the workbook's `form_id`.

`ImportTemplate` is the one entry point for a first upload and for every replacement. It refuses a bad file exactly as the inspection does, stores the workbook as a new revision on the package disk, and returns the queued operation (`context.revision_id` names the revision). It throws `OperationAlreadyRunning` while another import of the same template is queued or running, and stores nothing for the refused upload. The user must be an instance of the configured `models.user_model`.

The job then reads and checks the stored workbook and applies it in one database transaction. Either the template has the workbook's content and the revision is current, or nothing changed: a failed import leaves the template, its current revision and every owner's content exactly as they were, and needs no clean-up. Run a queue worker for the `operations.connection`; with the `sync` driver the import has finished when `handle()` returns.

What an import does:

- **Stable ids.** A module is matched on its key, a question on its name (in whichever module it now is), a list on its name and a choice on its name and cascade filter. A matched row keeps its id and is written only when it differs, so importing the same content twice writes no content row. An upload whose bytes equal the current revision adds a revision and changes nothing else.
- **Renames are not followed.** A workbook has no stable identifier, so a renamed question, choice or module is a removal and an addition. The import reports `possible_rename` when it looks like one (`owner_content` is true when an owner had text or a hide on the old item); that content stays with the old item. Rename with care once owners have translated a template.
- **Removal.** Content that left the workbook is removed, unless an owner depends on it: a question an owner has text on, a choice an owner hides or has text on, a list an owner added a choice to or uses, a module a form selects or an owner replaced. Such a row is retired (`retired_at`) and kept, reported as `content_retained`, and comes back with its id if a later workbook has it again. An import never changes or removes a row that belongs to an owner.
- **Settings.** `settings` and the default language follow the settings sheet when the workbook has one. The title, the Central form id, a module's label and its optional and replaceable flags, and a list's permissions are never touched.
- **Attachments.** Each file a question names (`select_one_from_file villages.csv`, an image in a `media::image` column) becomes an attachment definition of the template, unlinked until an administrator chooses its source (`attachment_unlinked`, a warning). A linked definition is never changed by an import.
- **Data tables.** The root and each repeat get a data table, a mapping and one variable per question that holds an answer. Table names start with the workbook's `form_id` and never collide: a taken name gets a numeric suffix. A mapping an administrator changed is left alone. A variable whose question left is retired.
- **Nothing else.** No form is deployed, republished or sent to ODK Central, and no other operation is started.

The issues of a run (local ones and ODK Central's) are in the operation's `context.issues`, errors first, as arrays for `WorkbookIssue::fromArray()`. At most `import.max_stored_issues` (500) are kept; `context.issues_omitted` counts the rest. `counts` holds what was created, updated, removed and retired, and `context.report` says whether anything `changed` and whether the upload was `identical`. Beside the codes above an import can raise:

| Errors | Warnings |
| --- | --- |
| `variable_type_conflict` (a question would change the type of a variable that another template also feeds) | `attachment_unlinked`, `attachment_unreferenced`, `possible_rename`, `owner_collision`, `content_retained`, `source_text_removed`, `mapping_path_absent`, `central_warning` (ODK Central converted the workbook with a warning) |

Two answers of ODK Central that a valid workbook can get (recorded on ODK Central v2026.3.1):

- A choice name that a list has more than once, which the package allows when the rows differ in their filter column (a district called `central` in two regions), is refused by ODK Central (`workbook_rejected_by_central`) unless the settings sheet has `allow_choice_duplicates` set to `yes`. ODK Central's message names the setting.
- A regional language such as `French - Senegal (fr-SN)` converts with a `central_warning`: ODK Central's converter does not read the regional tag as a language code. The import succeeds.

`owner_collision` means the import created a template question, choice, list or module with the name of one an owner already has under the template. Both rows are kept. Building a form will ask that owner to rename theirs.

A run fails with one of these codes (`odk-link::operations.failures.{code}`): `workbook_invalid`, `workbook_rejected_by_central`, `revision_missing` (the stored file is gone or is not the file that was uploaded), `central_check_unavailable` (ODK Central is not configured or did not answer the check; the template is unchanged and the import can be started again), or one of the general operation codes.

Events: `Events\TemplateImportCompleted` (after the import commits) and `Events\TemplateImportFailed`. A completed import sends one notification that is not kept (`id` `template_import_completed`) to the person who uploaded, or to the administrators when the system did; a failed one sends the usual failure notification. `TemplateRevision::state()` gives `current`, `imported`, `pending`, `failed` or `abandoned`. Every revision keeps its workbook, served by the download route.

`DeleteTemplate` also removes the data tables and variables an import created for the template, unless another template maps to the table or it holds records.

### Distributing a template and creating forms

A form is one owner's copy of a template's structure: which modules it takes, and in what order. It is created locally and nothing here deploys it or calls ODK Central.

```php
use Stats4sd\OdkLink\Core\Actions\CreateForm;
use Stats4sd\OdkLink\Core\Actions\DistributeTemplate;
use Stats4sd\OdkLink\Core\Actions\SetChoiceListSettings;
use Stats4sd\OdkLink\Core\Actions\SetModuleSettings;
use Stats4sd\OdkLink\Core\Actions\SyncFormWithTemplate;
use Stats4sd\OdkLink\Core\Actions\WithdrawTemplate;

$module = app(SetModuleSettings::class)->handle($actor, $module, isOptional: true, isReplaceable: false, label: 'Crops grown');
$list = app(SetChoiceListSettings::class)->handle($actor, $list, ownersMayAdd: true, ownersMayHide: false);

$result = app(DistributeTemplate::class)->handle($actor, $template);   // a form for every owner that should have one
$form = app(CreateForm::class)->handle($actor, $template, $team);      // or for one owner

app(SyncFormWithTemplate::class)->handle($actor, $form);
app(WithdrawTemplate::class)->handle($actor, $template);
```

**Module and list settings** are the administrator's and are not in the workbook, so no import sets or resets them. A module starts mandatory and not replaceable, with its key as its label; a list starts with both permissions off. `SetModuleSettings` takes both flags every time and keeps the label when none is given. It throws `Exceptions\ModuleSettingsRefused` for an owner's own module (`owner_module`) and when a module that owners have replaced would stop being replaceable (`replacements_exist`, with the owners in `$ownerIds`). Making an optional module mandatory puts it back into every form that had left it out and marks those forms stale; making a mandatory one optional changes no form. `SetChoiceListSettings` changes what owners may do from now on; it removes nothing an owner already did and marks no form.

**Who gets a form.** `CreateForm` gives one owner a form, and decides in this order:

1. A private template makes a form for its own owner only. For any other owner it throws `OwnerMismatch` before your authoriser is asked.
2. An inactive owner (`isActiveOwner()` false) is refused with `OwnerInactive`.
3. A withdrawn template (`withdrawn`), a template with no imported workbook (`not_imported`) and an owner whose `receivesTemplate($template)` says no (`not_eligible`) are refused with `Exceptions\TemplateNotAvailable`; `reason()` is the word in brackets and the message is `odk-link::import.refusals.{reason}`.
4. An owner has one form per template. Asking again returns the form it has, unchanged.

The new form takes the template's title and has one selection for each module of the template, in the template's order: mandatory modules included, optional ones left out.

`DistributeTemplate` does that for every owner of the configured owner model (for a private template, its one owner). It needs `templates.publish` once, on the template, not `forms.manage` for each owner. One owner that is refused does not stop the others: the `DistributionResult` has the ids of the forms `created`, and counts of owners that already had one (`existing`), were `notEligible` or were `inactive`. It is safe to run again, which is also how an owner added later gets its form. It runs in the request, with a constant number of queries for owners that get nothing and a handful per form created; for many thousands of owners call it from a queued job of your own.

`WithdrawTemplate` sets `withdrawn_at`: no new form can be made. Existing forms, their deployments and their data are untouched, and the template can still be imported into.

**Keeping forms in step.** When an import adds a module to the template, every form of an active owner gets a selection for it in the same transaction, placed immediately after the nearest earlier template module the form has (first when there is none), included unless the module is optional. Nothing the owner arranged is touched: selections are never removed, re-included or reordered, and a module the owner left out stays out. A module that left the workbook while forms select it is retired and stays in those forms until the owner takes it out. The forms of an inactive owner, or of an owner your application no longer returns, are passed over and caught up by the first import after the owner is active again. `SyncFormWithTemplate` does the same for one form on request, and changes nothing when the form is already in step.

**Stale forms.** `odk_forms.stale_since` and `stale_reason` say that a form's deployed version may no longer match its template: `template_import` when an import changed the template or gave the form a module, `module_settings` when a module became mandatory. The earliest unresolved change wins; a later one does not move it. An upload that changes nothing marks no form. Building a form (C4) clears the mark. The counters `forms_synced`, `forms_skipped_inactive` and `forms_marked` of an import's operation say what happened.

## An owner's form

Each owner has one form per template. These actions change what that form is built from. Each takes the acting `Actor` and the `Form`, asks the host's authoriser, and marks the form as possibly out of date when it changed something.

| Action | Ability | What it does |
| --- | --- | --- |
| `SetFormModules` | `forms.manage` | The order of the form's modules and which optional ones are included |
| `AddOwnerChoice`, `UpdateOwnerChoice`, `DeleteOwnerChoice` | `ownerChoices.manage` | The owner's own choices in a list that allows additions |
| `HideChoice`, `UnhideChoice` | `ownerChoices.manage` | Leaves a template choice out of this owner's form, in a list that allows it |
| `SetOwnerLanguages` | `forms.manage` | The languages of all the owner's forms, in order (takes the owner, not a form) |
| `SetOwnerText` | `texts.manage` | The owner's wording of one label, hint or message in one language; `null` removes it |
| `CopyModuleForOwner` | `forms.manage` | Starts the owner's replacement of a replaceable module as a copy of the template's, for the owner's users to edit |
| `ReplaceModule`, `ImportModuleReplacement` | `forms.manage` | Gives the owner its own content for a module, whole: as a `Forms\ModuleContent`, or from an uploaded workbook |
| `DiscardReplacement`, `ConfirmReplacement` | `forms.manage` | Goes back to the template's content, or keeps the replacement over a template module that has changed since |
| `CreateOwnerModule`, `UpdateOwnerModule`, `DeleteOwnerModule` | `forms.manage` | A module of the owner's own, in its form only |
| `AddOwnerQuestion`, `UpdateOwnerQuestion`, `DeleteOwnerQuestion` | `forms.manage` | One question of content the owner's users maintain |
| `CreateOwnerChoiceList`, `DeleteOwnerChoiceList` | `forms.manage` | A choice list of the owner's own, for its own questions |

A replacement is `managed_by` the `team` (its users edit it question by question) or the `host` (your application generates it and replaces it whole; the question actions refuse it). Listen for `Events\ModuleReplacementChanged` to react to a replacement being made, changed or discarded.

```php
$content = new ModuleContent([
    new ModuleRow(name: 'village', type: 'select_one villages', columns: ['required' => 'yes'], extra: [], texts: ['label' => ['en' => 'Village']]),
]);

app(ReplaceModule::class)->handle($actor, $form, $module, $content); // refused with every fault in $e->problems
```

`SetDataMapping::handle($actor, $template, $path, $table)` (`templates.manage`) sends the answers of the template's top level (`''`) or of a repeat (`/crop_rep`) to a data table you choose instead of the default one.

A refusal the user can act on is an `Exceptions\OwnerContentRefused` with a `reason()` and a translated message (`odk-link::forms.refusals.*`).

```php
$definition = app(ResolveFormDefinition::class)->handle($actor, $form);   // what the form contains now
$validation = app(ValidateFormDefinition::class)->handle($actor, $form);  // why it cannot be built, and warnings

$validation->passes();
foreach ($validation->blocking() as $problem) {
    $problem->code;      // Forms\ProblemCode
    $problem->message(); // odk-link::forms.problems.*
}
```

Both need `forms.manage` with `Access::View`. The definition lists the form's languages, modules, rows, choice lists, text (with whether it is the owner's and whether its source has changed since), attachments and data mappings.

## Building a form

A build is the exact record of one version of a form: the XLSForm workbook, the files it carries, and the data mapping it was made with. Builds are immutable, and the form's draft and its published version each point at one. A build is made by a deploy or a publish, never on its own: see "Deploying and publishing".

### Files a form carries

A template's workbook names files (`select_one_from_file villages.csv`, an `image` column). Each is a `TemplateAttachment`, and a form cannot be built until every file its own questions use has been supplied:

| Action | Ability | What it does |
| --- | --- | --- |
| `SetAttachmentFile::handle($actor, $attachment, $path, $originalName)` | `templates.manage` | Stores a file for the attachment on the private disk, at most `attachments.max_file_kilobytes` (10240). Throws `Exceptions\InvalidAttachmentUpload` (`unreadable`, `too_large`) |
| `SetAttachmentChoiceList::handle($actor, $attachment, $list)` | `templates.manage` | Makes the attachment a CSV written from a choice list of the same template. Each form gets the list as that form has it: without the choices its owner hides, with the owner's own |

Both mark every form of the template as possibly out of date. A module an owner leaves out takes its files with it: they are not sent.

### Your own CSV for a choice list

By default the CSV of a choice list has the columns `name`, `label` (the form's default language), `label_{tag}` for each language of the form, then the list's other columns. To write it from your own data, implement `Contracts\ChoiceListCsvProvider` and name the class in `odk-link.contracts.choice_list_csv`:

```php
class VillageCsv implements ChoiceListCsvProvider
{
    public function csvFor(ChoiceListCsvRequest $request): ?ChoiceListCsv
    {
        if ($request->attachmentName !== 'villages.csv') {
            return null; // the package's own table
        }

        $rows = Village::query()->where('team_id', $request->ownerId)->orderBy('code')->get()
            ->map(fn (Village $village) => [$village->code, $village->name, $village->district_code])->all();

        return new ChoiceListCsv(['name', 'label', 'district'], $rows);
    }
}
```

Return a table, not a file: the package writes the bytes, so the same table always gives the same file. The headings must include `name`, be non-blank and distinct, and every cell must be a string in a row as wide as the headings; anything else stops the build with `choice_list_csv_invalid`. The provider is called while the form's rows are locked, so it must only read, and must not call ODK Central.

A build is reused when nothing it is made from has changed, and that includes the CSV. When the data behind your provider changes, tell the package so that the forms read as out of date:

```php
app(MarkFormsStale::class)->forForms($formIds, MarkFormsStale::HOST_DATA);
```

### Where a form stands

```php
$state = app(ReadFormState::class)->handle($actor, $form); // forms.manage, View

$state->status();        // Forms\FormStatus: Closed, NeverDeployed, DraftOutOfDate, Published, DraftReady
$state->draft;           // Forms\DraftState: None, Current, OutOfDate
$state->live;            // Forms\LiveState: NotPublished, Current, Behind
$state->current;         // the queued or running deploy or publish, or null
$state->lastFailure;     // Forms\LastFailure with code and message(), until a later run succeeds
$state->needsDeploy();
$state->needsPublish();
```

For a list of forms use `Forms\FormState::forForms($forms)` after your own authorisation: it runs four queries for any number of forms and never calls ODK Central. Nothing is stored that these could disagree with: a form reads as published exactly when its draft and its published version are the same build and nothing has changed since.

### Downloading what was built

`Actions\DownloadBuildFile::handle($actor, $build, ?string $attachment = null)` streams the stored workbook of a build, or one of its files by name (`forms.deploy` with View on the build's form). It throws `ModelNotFoundException` for a file the build does not have.

### Why a form cannot be built

`ValidateFormDefinition` reports what stops a build. Building adds three problems of its own: `attachment_missing` (a file not supplied), `attachment_source_unavailable` (a file that comes from an entity list, which is not delivered yet) and `choice_list_csv_invalid`. A refused build is `Exceptions\BuildRefused` with the reason `form_invalid` and the full `validation()`; nothing is written. In a deploy or a publish the run fails with `form_invalid`, and its `context.problems` lists each blocking problem (`code`, `params`, at most 200).

## Deploying and publishing

Nothing is sent to ODK Central as a side effect. Four actions start a run, and each returns at once: the work is done by a queued job, one `odk_operations` row per form.

```php
$operation = app(DeployDraft::class)->handle($actor, $form);   // forms.deploy, Change
$operation = app(PublishForm::class)->handle($actor, $form);   // forms.publish, Change

$result = app(DeployOwnerDrafts::class)->handle($actor, $team);        // every form of one owner that needs it
$result = app(DeployTemplateDrafts::class)->handle($actor, $template); // every form of one template that needs it
$result->started;   // the queued operations, each with context.batch = $result->batch
$result->busy;      // form ids with a deploy or a publish already queued or running
$result->denied;    // form ids the actor may not deploy (DeployTemplateDrafts)
$result->closed;    // form ids that are closed
```

- **A deploy** builds the form as it is now and makes that build the form's draft on ODK Central, in the owner's own project (created the first time). An unchanged form reuses its build and sends nothing. **A publish** deploys first when the draft is not current, publishes it as a new version, gives the owner's app users access to it and puts a draft of the same version back, so the form can still be tested. A publish of what is already live does nothing and creates no version.
- **One at a time.** A form with a deploy or a publish queued or running refuses another with `Exceptions\OperationInProgress`. A closed form is `Exceptions\DeployRefused` (`form_closed`). The two batch actions pass over such forms and report them. Pass `onlyChanged: false` to start one for every form.
- **Resumable.** A run that fails or is killed can be started again. Each step reads ODK Central first and sends only what is missing: no second form, no second version for an unchanged build, no file uploaded twice. The first failure stays on its own operation.
- **Edits during a run.** A change made after the run read the form is not in that build and leaves the form marked, so `FormState` still says the draft is out of date.
- **Warnings.** When ODK Central warns about a workbook it is still deployed, and the warnings are in the operation's `context.central_warnings`. A workbook ODK Central rejects fails the run with `form_rejected_by_central`.

Failure codes of these runs, beside those of every operation: `form_invalid`, `build_inputs_changed`, `building_form_hook_failed`, `form_rejected_by_central`, `attachment_not_supplied`, `version_conflict`, `form_closed`, the provisioning codes and `central_request_failed`.

### Refreshing your own content just before a build

`Events\BuildingForm` (`formId`, `ownerId`, `templateId`, `operationId`) is dispatched by the job before it reads the form, outside any transaction. A listener that writes an owner's content, for example a module replacement generated from your own data, has its writes in the build.

```php
Event::listen(BuildingForm::class, function (BuildingForm $event) {
    // write what this owner's form should contain, through the package's actions
});
```

The listener must be synchronous: a queued listener runs after the build. An exception from it fails the run with `building_form_hook_failed`.

### Events and notifications

`Events\FormDraftDeployed` (`formId`, `ownerId`, `buildId`, `buildNumber`, `operationId`, `requestedBy`, `changed`, `warnings`) and `Events\FormPublished` (`formId`, `ownerId`, `buildId`, `centralVersion`, `previousBuildId`, `operationId`, `requestedBy`, `draftRefreshed`) are dispatched after the run's last write has committed. A deploy never emits `FormPublished`, and `FormPublished` is emitted once per published version. The package tells the user who started the run, or the administrators when there is none, through your `OperationNotifier` (`form_draft_deployed`, `form_published`).

### Testing a draft

`Actions\ReadDraftCredential::handle($actor, $form)` (`forms.deploy`, View) returns a `Central\DraftCredential` while the form's draft is current: `serverUrl()`, `collectSettings()` and `qrPayload()` for ODK Collect. Otherwise it throws `DeployRefused` (`draft_not_current`). The credential holds the draft token, a secret: it has no array, JSON or string form, and the token is stored encrypted.

### Deleting a form that is on ODK Central

`Actions\DeleteForm` asks ODK Central how many submissions the form has before it deletes anything, and refuses with the blocker `submissions_on_central` when there is one. Otherwise the form is deleted locally and then on ODK Central, after the local delete has committed. If ODK Central cannot be asked, nothing is deleted. If its delete fails afterwards, the form is left there and logged with its ids.

## Testing

```bash
composer test      # Pest, on MySQL: database odk_link_core_test must exist
composer analyse   # PHPStan
composer format    # Pint
```

The connection comes from `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD`; `phpunit.xml.dist` holds the defaults.

No test of this package reaches an ODK Central: each fakes it with `tests/Support/FakeOdkCentral.php`, which is held to the answers in `tests/fixtures/central`. The answers of sessions, projects, app users, assignments, drafts and the problems 400.15, 400.16, 403.1 and 409.3 are recorded from ODK Central v2026.3.1; the rest are written from its API reference (`tests/fixtures/README.md`). The client, project provisioning, the workbook check and app-user access were also run against that real server, from the reference app's opt-in suite ([apps/reference/tests/Central](../../apps/reference/tests/Central/README.md), 20 tests, 2026-12-22). A stopped or slow ODK Central, a lost answer and parallel first requests are proved against the fake and on two MySQL connections only.

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Credits

- [Stats4SD](https://github.com/stats4sd)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
