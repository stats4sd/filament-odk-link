# Upgrading

This file collects breaking changes as they land. It becomes the migration guide for the first release of `stats4sd/odk-link-core` and `stats4sd/odk-link-filament` (restructuring step 8).

## From `stats4sd/filament-odk-link` to `stats4sd/odk-link-core` + `stats4sd/odk-link-filament`

### Before deploying

Drain the queue (`php artisan queue:work --stop-when-empty`, or let Horizon finish). Queued jobs, queued Excel exports and failed jobs store serialized class names under the old namespace. They cannot be migrated and will fail after the upgrade.

### Composer

```bash
composer remove stats4sd/filament-odk-link
composer require stats4sd/odk-link-core            # headless core only
composer require stats4sd/odk-link-filament        # Filament UI; pulls in the core
```

### Names

| Thing | Before | After |
| --- | --- | --- |
| Core PHP namespace | `Stats4sd\FilamentOdkLink\` | `Stats4sd\OdkLink\Core\` |
| Filament PHP namespace | `Stats4sd\FilamentOdkLink\Filament\`, `\Forms\`, `\Testing\`, `\OdkLinkAdmin` | `Stats4sd\OdkLink\Filament\` (the `Filament\` level is dropped: `...\Filament\OdkAdmin\...` becomes `Stats4sd\OdkLink\Filament\OdkAdmin\...`) |
| Seeders | `Stats4sd\FilamentOdkLink\Database\Seeders\` | `Stats4sd\OdkLink\Core\Database\Seeders\` |
| Config file and key | `config/filament-odk-link.php`, `config('filament-odk-link.*')` | `config/odk-link.php`, `config('odk-link.*')` |
| Publish tags | `filament-odk-link-config`, `filament-odk-link-migrations`, `filament-odk-link-views` | `odk-link-config`, `odk-link-migrations`, `odk-link-views` |
| Install command | `filament-odk-link:install` | `odk-link:install` |
| View namespace | `filament-odk-link::` | `odk-link::` |
| Filament asset package and stylesheet id | `stats4sd/filament-odk-link`, `filament-odk-link-styles` | `stats4sd/odk-link-filament`, `odk-link-styles` |
| Broadcast event names (`broadcastAs`) | `FilamentOdkLink.XlsformTemplateWasImported` etc. | `OdkLink.XlsformTemplateWasImported` etc. |
| Event service provider | `FilamentOdkLinkEventServiceProvider` | `OdkLinkEventServiceProvider` |
| Facade | `FilamentOdkLink` alias and `Stats4sd\FilamentOdkLink\Facades\FilamentOdkLink` | removed (it was empty) |
| Env keys | `ODK_*`, `MAIN_OWNER_TYPE` | unchanged |

### Steps

1. Replace `Stats4sd\FilamentOdkLink\` across your app with `Stats4sd\OdkLink\Core\`. For UI classes, use `Stats4sd\OdkLink\Filament\` as shown above. That includes published migrations, which import `Support\ConfiguredModels`, and your config file.
2. Rename `config/filament-odk-link.php` to `config/odk-link.php`, and replace every `config('filament-odk-link.` call in your app.
3. If you published the views, move `resources/views/vendor/filament-odk-link` to `resources/views/vendor/odk-link`.
4. Publish and run the new migration that rewrites stored class names:
   ```bash
   php artisan vendor:publish --tag=odk-link-migrations   # existing files are skipped
   php artisan migrate
   ```
   `*_rename_odk_link_class_names` rewrites `Stats4sd\FilamentOdkLink\…` values in the polymorphic type columns `media.model_type`, `xlsform_templates.owner_type`, `submissions.primary_data_subject_type`, `odk_projects.owner_type`, `entities.model_type`, `language_strings.linked_entry_type`, `datasets.model_type` and `datasets.entity_model`. Your own class names are left alone. If you store package class names in columns of your own, rewrite them yourself.
5. `php artisan filament:assets` to publish the stylesheet under its new key. Delete the old `public/css/stats4sd/filament-odk-link/` directory.
6. Front-end listeners for the package's broadcast events must use the new names, with a leading dot in Echo: `.OdkLink.XlsformTemplateWasImported`.
7. `php artisan optimize:clear`.

## Part C, milestone C2a: the old schema and everything bound to it is removed

A fresh database is required. There is no in-place upgrade: drop the old package tables (or `migrate:fresh`) and delete the published copies of the old package migrations, including `create_media_table` and `rename_odk_link_class_names`. The replacement schema is described under "New schema" below; the features land in the following C2 to C10 milestones.

### Removed

| Group | Removed |
| --- | --- |
| Migrations | All 35 (`000_create_datasets_table` to `035_rename_odk_link_class_names`, and `0000_create_media_table`). The core no longer ships a `media` migration |
| Models | Everything under `Models\OdkLink\` (models, `Abstracts`, `Interfaces`, `Traits`, `XlsformLanguages`), and `Models\Continent`, `Country`, `Region` |
| Owner and user traits | `HasXlsforms`, `HasXlsformTemplates`, `HasSubmissions`, `HasOdkCentralAccount` and the other traits in `Models\OdkLink\Traits` |
| Jobs | Everything under `Jobs\` |
| Imports | Everything under `Imports\XlsformTemplate\` except `XlsformTemplateValidator` |
| Exports | Everything under `Exports\` |
| Events and listeners | Everything under `Events\` and `Listeners\`, `OdkLinkEventServiceProvider`, the public `xlsforms` broadcast channel |
| Concerns | `NotifiesOnJobFailure`, `ResetsProcessingOnFailure` |
| Commands | `odk:trs`, `odk:test-csv-media-generation`, `odk:get-submissions-quietly`, `odk:poll-for-odk-data`, `app:update-xlsform-drafts`, `app:generate-submissions`. Only `odk-link:install` remains |
| Route and controller | `GET /odk/submissions/{submission}/update` (`submission.update`), `Http\Controllers\SubmissionController`, `routes/web.php` |
| Central client | Traits `OdkUserService`, `OdkDatasetService`, `OdkFormService`, `OdkFormMediaService`, `OdkSubmissionService`; `OdkLinkService::authenticateAsUser()`; `OdkProjectService::createProjectAppUser()` |
| Services | `UpdateXlsformTitleInFile`, `XlsformTranslationHelper` (and its singleton), `XlsformValidationHelper::validateColumnHeadersWithLanguageString()`, `HelperService::getModels()`, `getModelByTablename()`, `getCurrentOwner()`, `createCsvLookupFile()` |
| Current owner | `Contracts\CurrentOwnerResolver`, `Support\CurrentOwner`, `Support\NullCurrentOwnerResolver`. No replacement: the core has no ambient tenant |
| Model registry | `Support\ConfiguredModelRegistry` |
| Seeder and factory | `Database\Seeders\PlatformSeeder`, `Database\Factories\ModelFactory` |
| Config keys | `models.registry`, `contracts.current_owner_resolver`, `owners.main_type` (`MAIN_OWNER_TYPE`), `odk.aggregator` (`ODK_SERVICE`), `odk.project-password` (`ODK_PROJECT_PASSWORD`) |
| Filament package | Every resource under `OdkAdmin\Resources`, both widgets, `Forms\Components\*`, `Traits\RedirectsToListAfterSave`, `Support\FilamentCurrentOwnerResolver` and all 15 views. `OdkLinkAdmin` registers nothing and no longer discovers directories |

### New schema

28 migrations (`001_create_odk_languages_table` to `028_add_odk_cyclic_references`) create 27 tables, all prefixed `odk_`. MySQL 8.0.16 or later is required: the schema uses stored generated columns, `utf8mb4_bin` identifier columns and an enforced check constraint.

| Group | Tables |
| --- | --- |
| Questionnaire and choices | `odk_templates`, `odk_template_revisions`, `odk_modules`, `odk_module_variants`, `odk_survey_rows`, `odk_template_attachments`, `odk_choice_lists`, `odk_choices`, `odk_hidden_choices` |
| Languages, forms and builds | `odk_languages`, `odk_owner_languages`, `odk_texts`, `odk_forms`, `odk_form_modules`, `odk_form_builds` |
| Access and operations | `odk_projects`, `odk_app_users`, `odk_app_user_forms`, `odk_operations` |
| Submissions and collected data | `odk_submissions`, `odk_submission_attachments`, `odk_data_tables`, `odk_data_mappings`, `odk_variables`, `odk_records` |
| Reference data | `odk_entity_lists`, `odk_entities` |

What the host must provide before running them:

- **A fresh database.** None of the old tables is migrated. Old and new table names overlap (`odk_projects`), so the old tables must be gone first.
- **The owner and user tables, migrated first.** The package migrations create foreign keys to the tables of `odk-link.models.form_owner` and `odk-link.models.user_model`. Published package migrations must sort after the migrations that create those tables. A missing or wrong setting stops the first migration that needs it with a `HostNotConfigured` message naming the config key, the class, the table or the key column.
- **Unsigned big integer keys on both.** The owner key and the user key must be `BIGINT UNSIGNED` (Laravel's `$table->id()`). UUID and ULID keys are not supported: owner key 0 is reserved for rows shared with every owner.
- **The media library's own migration.** The core no longer ships a `media` table. Publish and run Spatie's: `php artisan vendor:publish --tag=medialibrary-migrations`. A host that already uses spatie/laravel-medialibrary has it.

Consequences to plan for:

- Every foreign key to the owner table is `RESTRICT`. An owner (team) that has any ODK Link row, including operation history, cannot be deleted by the host. Deleting a user is allowed and empties `created_by` and `requested_by`.
- Rolling the package migrations back does not need the host configuration: each `down()` drops its own table only.

### New models

The 27 tables each have a model in `Stats4sd\OdkLink\Core\Models\` (flat: `Models\Template`, `Models\Form`, `Models\Submission`, …). The `Models\OdkLink\` namespace is gone and no old class name maps one-to-one to a new one. No feature uses the models until the following milestones.

- **No host trait.** The owner and user models need no package trait or relation. Package models reach them through `owner`, `creator` and `requester` relations resolved from `odk-link.models.form_owner` and `odk-link.models.user_model`.
- **No mass assignment of service-owned columns, no global unguarding.** The package works with Eloquent's default guard. A host that calls `Model::unguard()` globally removes that protection from the package models too.
- **Morph aliases.** Polymorphic type columns (`odk_texts.item_type`, `odk_operations.subject_type`, `media.model_type` for package files) hold stable aliases such as `odk_survey_row`, not class names. The provider merges the 27 aliases of `Support\MorphAliases::MAP` into Eloquent's morph map. It does not enforce or require a morph map, and it never maps a host model, so your own polymorphic relations and your owner model's morph class are unchanged. A host that calls `Relation::enforceMorphMap()` or `requireMorphMap()` itself keeps working in either boot order. The owner as the subject of an operation is stored as the literal `odk_owner`.
- **Files are stored on one disk**, `config('odk-link.storage.disk')`, never on the media library's default disk. See "Private storage and downloads" under C2b; `storage.xlsforms` and `storage.media` are no longer read.
- **Factories** for all 27 models ship in `Stats4sd\OdkLink\Core\Database\Factories`. Where a row needs an owner they call `factory()` on your owner model, so give it `HasFactory` in tests or pass `->ownedBy($owner)`.

### Changed contracts

| Contract | Before | After |
| --- | --- | --- |
| `FormOwner` | `getName()` and sixteen relation and lookup-list methods, normally through `HasXlsforms` | `isActiveOwner(): bool`, `receivesTemplate(Template $template): bool`, `ownerName(): string`. Implement them on the owner model; no trait |
| `SubmissionProcessor` | `process(Models\OdkLink\Submission $submission)` | `process(Support\SubmissionChange $change)`: a readonly value with `formId`, `ownerId`, `centralId`, `submissionId`, `revision` and `outcome` (`Support\SubmissionOutcome`: `New`, `Revised`, `Removed`). Nothing calls it until C9 |
| `OdkLinkService::updateProject()` | `(OdkProject $odkProject, string $newName)` | `(int $projectId, string $newName)`, the Central project id |
| `OdkLinkService::archiveProject()` | `(OdkProject $odkProject)` | `(int $projectId, string $name)` |

### Steps

1. Drop the old tables, delete the old published package migrations, then `php artisan vendor:publish --tag=medialibrary-migrations` (if the app has no `media` migration) and `php artisan vendor:publish --tag=odk-link-migrations`. Check that the new files sort after the migrations for your owner, user and media tables, then `php artisan migrate`.
2. Remove `use HasXlsforms` (and any other package trait) from the owner and user models and implement the three `FormOwner` methods.
3. Re-publish the config or delete the removed keys from your copy. A copy that still lists `models.registry` loads, but names classes that no longer exist.
4. Remove calls to the removed commands from your scheduler and to `PlatformSeeder` from your seeders.
5. Rewrite a host `SubmissionProcessor` against `SubmissionChange`.

## Part C, milestone C2b: host API

The package now validates the host, denies everything until the host grants it, keeps its files on a private disk and serves them through one authorised route.

### Renamed and removed

| Thing | Before | After |
| --- | --- | --- |
| Administrator contract | `Contracts\RoleResolver::notificationRecipients()` | `Contracts\AdministratorResolver::administrators()` |
| Its default | `Support\EmptyRoleResolver` | `Support\NoAdministrators` |
| Its config key | `contracts.role_resolver` | `contracts.administrators` |
| Central endpoint | `odk.base_endpoint` | Removed. The client derives it from `odk.url` (`ODK_URL`, no trailing slash, no `/v1`) |
| Storage keys | `storage.xlsforms`, `storage.media` | `storage.disk` (`ODK_LINK_DISK`, default `local`) |
| Central credentials default | `ODK_USERNAME` and `ODK_PASSWORD` default to `''` | Default to `null` |
| Legacy callbacks | `submission.process_method`, `submission.foreign_key_process_method` rejected when populated, at the first use of the processor | Rejected when present at all, by boot validation (`config.legacy.*`) |
| `Support\ConfiguredContracts::validateSubmissionConfiguration()` | Public method | Removed; `Host\HostConfiguration` reports the legacy keys |
| `Exceptions\HostNotConfigured::configMissing()`, `notAModel()` | Named constructors | Removed; the messages come from `HostConfiguration` |

### New config keys

| Key | Default | Purpose |
| --- | --- | --- |
| `contracts.authorizer` | `Authorization\DenyAllAuthorizer` | The host's `Contracts\OdkLinkAuthorizer` |
| `contracts.administrators` | `Support\NoAdministrators` | The host's `Contracts\AdministratorResolver` |
| `storage.disk` | `env('ODK_LINK_DISK', 'local')` | The one private disk for package files |
| `routes.enabled`, `routes.prefix`, `routes.middleware` | `true`, `odk-link`, `['web', 'auth']` | The download route |
| `languages.additional` | `[]` | Regional tags to install, for example `'fr-SN' => 'French (Senegal)'` |

Laravel merges a published config with the package's at the top level only. A published `config/odk-link.php` that has a `contracts`, `storage` or `routes` block without the new keys does not inherit them: re-publish the file (`php artisan vendor:publish --tag=odk-link-config --force`) and re-apply your values, or add the keys by hand. A missing `contracts.*` key selects the package default (deny all); a missing `storage.disk` is reported as `storage.disk.missing`.

### New preconditions

`Host\HostConfiguration` checks the configuration without touching the database and lists every problem at once, each with a stable code:

| Code | Requirement |
| --- | --- |
| `owner_model.missing`, `.invalid`, `.contract`, `.key` | `models.form_owner` is set, is a concrete Eloquent model with no required constructor argument, implements `FormOwner`, and has an auto-incrementing integer key |
| `user_model.missing`, `.invalid`, `.contract`, `.key` | The same for `models.user_model` and `PlatformUser` |
| `contract.authorizer`, `.submission_processor`, `.administrators`, `.operation_notifier` | Each configured class is an instantiable implementation of its contract. `null` selects the default |
| `storage.disk.missing` | `storage.disk` names a disk in `config/filesystems.php` |
| `storage.disk.public` | That disk is not `public`, has no `visibility => public`, and is not a local root under `public/` or `storage/app/public` |
| `config.legacy.{key}` | None of `models.registry`, `contracts.role_resolver`, `contracts.current_owner_resolver`, `storage.xlsforms`, `storage.media`, `owners.main_type`, `odk.aggregator`, `odk.project-password`, `odk.base_endpoint`, `submission.process_method`, `submission.foreign_key_process_method` is still in your config file |

When it runs:

- **Every web request.** Outside the console the provider throws `Exceptions\HostNotConfigured` at boot, so a misconfigured host answers 500 on every page, with the full list in the log. Fix the configuration before deploying; `php artisan odk-link:check` in the deploy pipeline catches it first.
- **Not at console boot.** `odk-link:install`, `vendor:publish`, `config:cache`, `package:discover` and your own commands start on an unconfigured host. Package commands and package migrations assert for themselves: a package migration that names a host table now fails on any problem in the list, not only on a problem with that table's model.
- **Under Octane, queue workers and the scheduler** the application boots in the console, so nothing is thrown at boot. Run `odk-link:check` on deploy.

`Support\OdkLinkStorage::disk()` throws `Exceptions\MissingPrecondition` when the disk is missing or publicly readable, in every process.

### Authorisation

Nothing is allowed until the host says so. `Authorization\AccessGate` is the single entry point; it asks the host's `Contracts\OdkLinkAuthorizer`, whose default, `DenyAllAuthorizer`, returns false. A host must name its own authoriser in `contracts.authorizer` (or bind `Authorization\GateAuthorizer` and define the `odk-link.*` gates) before any user can do anything, including downloading a file. See "Authorisation" in the README.

### New commands

| Command | Purpose |
| --- | --- |
| `odk-link:install-languages {--refresh-names}` | Installs ISO 639-1 plus `languages.additional` into `odk_languages`. Safe to run again; never deletes. There is no language seeder |
| `odk-link:check` | Prints every configuration, table, language, Central, queue and storage problem. Exit code 1 on any error, 0 with warnings only |

`odk-link:install` now also installs the languages (when the host is configured and the tables exist) and runs the check.

### Private storage and downloads

- Package files (template workbooks and attachments, build workbooks and attachments, submission attachments, operation input files) are stored on `storage.disk` only. We recommend a [dedicated private disk with serving disabled](README.md#recommended-host-configuration). Changing the disk setting affects new uploads. Existing media retain their recorded disk until migrated.
- The package never generates a public or temporary URL for a file.
- One route serves them: `GET {routes.prefix}/files/{uuid}`, named `odk-link.files.download`, behind `routes.middleware`. It answers 404 for an unknown file or a file that is not the package's, 401 or a redirect for a guest, 403 unless the host's authoriser grants the view, and otherwise streams the file as an attachment with `X-Content-Type-Options: nosniff`.
- The `auth` middleware redirects a guest to the route named `login`. A host without one (a Filament-only app, for example) must say where guests go, with `$middleware->redirectGuestsTo(...)` in `bootstrap/app.php`, or the guest gets a 500.
- A host that sets `routes.enabled` to `false` serves files from its own controller through `Actions\DownloadFile::handle(Actor $by, Media $media)`, which applies the same check.

### Steps

1. Rename your `RoleResolver` implementation to implement `AdministratorResolver` (`administrators()`), and the config key to `contracts.administrators`.
2. Re-publish the config or edit your copy: remove the legacy keys, add `contracts.authorizer`, `storage.disk`, `routes` and `languages`.
3. Write an `OdkLinkAuthorizer` and name it in `contracts.authorizer`.
4. Move any package file off a public disk and set `ODK_LINK_DISK` if `local` is not the disk you want.
5. `php artisan migrate`, `php artisan odk-link:install-languages`, then `php artisan odk-link:check` until it exits 0. Add the check to your deploy pipeline.
6. Replace a language seeder of your own with a call to `odk-link:install-languages`.

## Part C, milestone C2c: operations and deletion guards

Nothing is renamed or removed. No migration is added.

### Notification payload

`Support\OperationNotification` has three new nullable constructor parameters, appended after the existing ones: `operationId`, `subjectLabel`, `ownerName`. A host `OperationNotifier` keeps working unchanged. The package now produces notifications (C2b had no producer): one for each failed operation, subject to the repeat rule below. `title` and `body` of these are plain text that includes labels written by users, so a notifier that renders HTML must escape them. The Filament notifier does.

### New config keys

| Key | Default | Purpose |
| --- | --- | --- |
| `operations.connection` (`ODK_LINK_QUEUE_CONNECTION`) | `null` | Queue connection for operation jobs. Null uses the application default |
| `operations.queue` (`ODK_LINK_QUEUE`) | `null` | Queue for operation jobs |
| `operations.queued_timeout` | `900` | Seconds a run may wait for a worker |
| `operations.running_timeout` | `600` | Seconds between checkpoints before a run is taken over. The connection's `retry_after` must exceed it |
| `operations.close_expired_schedule` | `true` | Schedule `odk-link:close-expired-operations` every minute |
| `notifications.repeat_after` | `1440` | Minutes before the same failure cause notifies again |

A published config without these blocks behaves as the defaults above.

### New command and schedule

`odk-link:close-expired-operations` closes runs that have timed out and notifies their failure. The package adds it to the application schedule every minute, without overlapping, unless `operations.close_expired_schedule` is false. The application scheduler must run in production (`schedule:run` from cron, or `schedule:work`); without it a timed-out run is closed only when the next run starts on the same subject.

### New translations

`odk-link::operations.*` and `odk-link::deletion.*` (English). Publish with `php artisan vendor:publish --tag=odk-link-translations`.

### Deletion

- Thirteen models now refuse `delete()` with `Exceptions\DeletionRefused` when something depends on the row (see "Deleting" in the README). Code that deleted these models directly must catch the refusal or call `deletionImpact()` first, and should use `Actions\DeleteTemplate` and `Actions\DeleteForm` to remove a template or form with its content.
- **Owner deletion.** Deleting an owner (your form-owner model) that has any ODK Link row has been refused by the database since C2a, as a `QueryException` from a `RESTRICT` foreign key. Optionally add `Stats4sd\OdkLink\Core\Deletion\GuardsOwnerDeletion` to the owner model to get a `DeletionRefused` with a readable reason instead, before any of the model's own `deleting` hooks listed after it run. The trait also refuses a soft delete of an owner with ODK Link rows.

### Steps

1. Add the `operations` and `notifications` blocks to your published config if you want to change a default.
2. Make sure the scheduler and a queue worker run, and that the queue connection's `retry_after` is greater than `operations.running_timeout`.
3. Optionally add `GuardsOwnerDeletion` to your owner model.
4. Check that your `OperationNotifier` escapes `title` and `body` if it renders HTML.

## Part C, milestone C3a: workbook reading and the queue check

Nothing is renamed or removed. No migration is added.

### New: workbook inspection

`Actions\InspectTemplateWorkbook::handle(Actor $by, WorkbookUpload $file, ?Template $template = null, $owner = null)` returns a `WorkbookInspection` (importable, issues, checksum, summary) and stores nothing. The classes that read a workbook are in `Imports\Workbook`. See "Templates and imports" in the README for the rules and the issue codes.

### Removed classes

`Imports\XlsImport`, `Imports\XlsformTemplate\XlsformTemplateValidator`, `Services\XlsformValidationHelper` and `Exceptions\XlsformValidationException` are removed. Move any use of them to `InspectTemplateWorkbook`. `XlsformValidationHelper::validateTypeOrOther()` is the `or_other_unsupported` issue.

### Workbook rules now enforced

A workbook that the old import accepted may be refused. Each rule has an issue code that names it:

- The survey sheet needs a `module` column, and every row needs a module key, closing rows included. No module is generated for a row without one.
- A module's rows are together, and a group or repeat is closed in the module that opens it.
- A language is written `Name (tag)` and its tag must be installed. A text column with no language needs `default_language` in the settings sheet.
- `or_other` is refused.
- `localisable_module` and `localisable` are ignored with a warning.
- A question name is never rewritten. A name with a space or another character ODK does not accept is refused, as is a row with a type and no name.
- Only `.xlsx` is read.

### New config keys

| Key | Default | Purpose |
| --- | --- | --- |
| `import.max_file_kilobytes` | `10240` | Largest workbook accepted |
| `import.max_rows` | `20000` | Most rows in the `survey` and `choices` sheets together |

A published config without the `import` block behaves as the defaults above.

### New translations

`odk-link::import.issues.*` (one sentence per issue code, plus `unknown`) and `odk-link::import.upload.*` (English).

### Queue `retry_after`

`odk-link:check` now compares the `retry_after` of the connection operation jobs are sent to (`operations.connection`, else `queue.default`) with the time a job may run: nine tenths of `operations.running_timeout`, 540 seconds by default.

| Code | Level | When |
| --- | --- | --- |
| `queue.retry_after` | warning | `retry_after` is not above the job timeout. Laravel's default of 90 is too low |
| `queue.retry_after_unknown` | warning | The connection has no `retry_after` setting (SQS: check the queue's visibility timeout by hand) |

Both are warnings: the check still exits 0. With a value that is too low the queue hands a running job to a second worker and a run that is still working is closed as failed. `Operations\OperationJob::timeoutSeconds()` is the number the check uses.

### Steps

1. Set the `retry_after` of your queue connection above 540, for example `DB_QUEUE_RETRY_AFTER=660` or `REDIS_QUEUE_RETRY_AFTER=660` with Laravel's stock `config/queue.php`, and run `php artisan odk-link:check`.
2. Add the `import` block to your published config if you want to change a limit.
3. Check your workbooks with `InspectTemplateWorkbook` before the import that follows starts refusing them.

## Part C, milestone C3b: template import

Nothing is renamed or removed. No migration is added.

### New actions

- `Actions\CreateTemplate::handle(Actor $by, string $title, $owner = null): Template` creates an empty template with a generated ODK Central form id.
- `Actions\ImportTemplate::handle(Actor $by, Template $template, WorkbookUpload $file): Operation` stores a workbook as a revision and queues `Jobs\ImportTemplateJob`. It replaces the old behaviour of importing when a file was attached to a template: nothing imports on a media event any more.

Both need `templates.manage` with `Access::Change`. See "Templates and imports" in the README for what an import does and reports.

### Behaviour to know about

- An import is one job and one transaction. It needs a queue worker on `operations.connection`, with `retry_after` above the job timeout (see C3a).
- A renamed question, choice or module is not followed: it is a removal and an addition, reported as `possible_rename`.
- ODK Central does not check a workbook until C5. Every import records the warning `central_check_skipped` and its notification says so. (Changed in C5: see "Part C, milestone C5".)
- A successful import notifies the person who uploaded (or the administrators) once, with a notification that is not stored. Its `id` is `template_import_completed`.
- `DeleteTemplate` now also deletes the data tables and variables that exist only for the template: a table no other template maps to and that holds no record. Its `DeletionImpact` lists them as `data_tables` and `variables`, and an owner's variable in such a table is an `owner_content_exists` blocker.

### New config key

| Key | Default | Purpose |
| --- | --- | --- |
| `import.max_stored_issues` | `500` | Most issues kept on the operation of one import; the rest are counted |

### New events and bindings

`Events\TemplateImportCompleted`, `Events\TemplateImportFailed`. `Central\WorkbookChecker` is bound to a checker that never answers until C5 binds the real one; do not bind your own.

### New translations

`odk-link::operations.failures.workbook_invalid`, `workbook_rejected_by_central`, `central_check_unavailable`, `revision_missing`, and `odk-link::operations.notifications.import_completed_title`, `import_completed_body`, `import_completed_unchanged`, `import_completed_warnings`, `import_completed_unchecked`.

### Steps

1. Add `import.max_stored_issues` to your published config if you want another limit.
2. Replace any code that attached a workbook to a template with a call to `ImportTemplate`.
3. Make sure a queue worker runs for operation jobs.

## Part C, milestone C3c: distribution and forms

Nothing is renamed or removed. No migration and no config key is added.

### New actions

| Action | Ability (`Access::Change`) | What it does |
| --- | --- | --- |
| `Actions\SetModuleSettings::handle(Actor $by, Module $module, bool $isOptional, bool $isReplaceable, ?string $label = null): Module` | `templates.manage` | A template module's label and its optional and replaceable flags |
| `Actions\SetChoiceListSettings::handle(Actor $by, ChoiceList $list, bool $ownersMayAdd, bool $ownersMayHide): ChoiceList` | `choiceLists.manage` | Whether owners may add choices to a template list and hide its choices |
| `Actions\DistributeTemplate::handle(Actor $by, Template $template): DistributionResult` | `templates.publish` | A form for every active owner whose `receivesTemplate()` says yes |
| `Actions\CreateForm::handle(Actor $by, Template $template, Model&FormOwner $owner): Form` | `forms.deploy` | One owner's form of a template |
| `Actions\WithdrawTemplate::handle(Actor $by, Template $template): Template` | `templates.publish` | Stops new forms of a template |
| `Actions\SyncFormWithTemplate::handle(Actor $by, Form $form): FormSyncResult` | `forms.deploy` | Gives one form the modules its template gained |

No ability is added: the nine of C2b are used. See "Distributing a template and creating forms" in the README.

### Behaviour to know about

- **`FormOwner::receivesTemplate()` is now called.** It decides which owners `DistributeTemplate` gives a form and whether `CreateForm` may. It is called while a database transaction is open, up to twice for an owner that gets a form: keep it cheap, free of side effects and free of requests to other servers. `isActiveOwner()` is asked first.
- **An import now writes to forms.** Each import adds a selection for every new template module to every form of an active owner, and sets `stale_since` and `stale_reason` on the forms of a template it changed. Both happen inside the import's one transaction. It still deploys nothing and starts no other operation.
- **A private template makes a form for its owner only.** `CreateForm` throws `OwnerMismatch` for any other owner, whoever asks.
- **Nothing reads the stale mark yet.** Building and deploying a form arrive with C4 and C7.
- An import that changes many texts now writes them in one statement per 500, not one each.

### New exceptions and translations

`Exceptions\TemplateNotAvailable` (`withdrawn`, `not_imported`, `not_eligible`) and `Exceptions\ModuleSettingsRefused` (`owner_module`, `replacements_exist`). Their messages are `odk-link::import.refusals.{reason}`; republish or extend your translations if you keep copies.

### Bindings

`Imports\Template\FormModuleSynchroniser` is bound to `DatabaseFormModuleSynchroniser`. Do not bind your own.

### Steps

1. Check your owner model's `receivesTemplate()` and `isActiveOwner()`: they now decide who gets a form.
2. Map `templates.publish`, `choiceLists.manage` and `forms.deploy` in your authoriser if it decides by ability.
3. Call `DistributeTemplate` after a template's first import, and again when an owner is added.

## Part C before C4 — five new abilities

Hosts that check individual abilities should update their authoriser or `odk-link.*` gates and any exhaustive matches on `Ability`. These changes supersede the C2 and C3 mappings above. Grant deletion separately where intended.

| Change request | Previous ability | Required ability |
| --- | --- | --- |
| Create or synchronise one owner's form | `forms.deploy` | `forms.manage` |
| Delete a form | `forms.deploy` | `forms.delete` |
| Delete a template | `templates.manage` | `templates.delete` |
| Start an archive at platform scope | `templates.publish` | `owners.archive` |

Reserve `appUsers.manage` for app users, assignments and QR codes in C5. Distribution still checks `templates.publish` once on the template. Build downloads still use `forms.deploy` with View. Pulls still use `submissions.view` with Change. Hosts that decide by scope and access alone retain their existing grants.

## Part C, milestone C5: the ODK Central client, the workbook check, projects and app users

C5a rebuilds the client and adds the check of a workbook on ODK Central and an owner's project there. C5b adds app users and form access.

### Imports now need ODK Central

Every import asks ODK Central to convert the workbook, and an import whose workbook was not checked fails with `central_check_unavailable`; the template is unchanged. Until C5 such an import went on with the warning `central_check_skipped`. Set `ODK_URL`, `ODK_USERNAME` and `ODK_PASSWORD` before importing. The account needs to create a project, or to manage the project named by `ODK_PLATFORM_PROJECT_ID`; the check uses a draft-only form there, one per template, that is never published. A host test that imports a workbook binds its own `Central\WorkbookChecker` (see the reference app's `tests/Support/PassingWorkbookChecker.php`).

### Removed

| Removed | Replacement |
| --- | --- |
| `Services\OdkLinkService` (`authenticate()`, `forgetToken()`, `createProject()`, `updateProject()`, `archiveProject()`) and its trait `Services\OdkLinkServices\OdkProjectService` | `Central\CentralClient` with `Central\ProjectsEndpoint` and `Central\FormsEndpoint`; `Actions\EnsureProject` creates a project. Nothing renames or archives a project until `ArchiveOwner` (C9) |
| `Exceptions\OdkCentralRequestException` | `Exceptions\CentralRequestFailed` |
| `Central\UnavailableWorkbookChecker` | `Central\CentralWorkbookChecker`, bound to `Central\WorkbookChecker` |
| `Events\TemplateImportCompleted::$centralChecked` | None: a completed import was always checked |
| Issue code `central_check_skipped` and its sentence `odk-link::import.central_check_skipped` | The failure `central_check_unavailable` |
| Sentence `odk-link::operations.notifications.import_completed_unchecked` | None |
| `central_checked` in an import operation's `context.report` | None |
| The cache key `odk-token` | `odk-link:central:session:{key}`, encrypted, one per server and account. Nothing reads the old key; it expires by itself |
| The 57-character limit on a project's name | Names are `{prefix} - {owner name}`, cut at 255 characters |

### New config keys

| Key | Default | Purpose |
| --- | --- | --- |
| `odk.project_prefix` | `env('ODK_PROJECT_PREFIX')`, then `app.name` | Starts the name of every project the package creates |
| `odk.shared_app_user_name` | `Shared access` | The display name of an owner's shared app user |
| `odk.http.connect_timeout`, `odk.http.timeout`, `odk.http.upload_timeout` | `5`, `30`, `120` | Seconds allowed for a connection, a request and an upload |
| `odk.http.get_attempts` | `3` | How often a read is sent when ODK Central does not answer |

A published `config/odk-link.php` replaces the package's `odk` block. Each key is read with its default, so a file published before C5 keeps working; add the keys to change them.

### App users (C5b)

Nothing public was removed in C5b. New: the actions `EnsureAppUser`, `CreateEnumeratorAppUser`, `SetAppUserForms`, `RevokeAppUser` and `ReadAppUserCredential`, all under `appUsers.manage` (reserved before C4), the exception `Exceptions\AppUserRefused` and the translation file `resources/lang/en/access.php` (`odk-link::access.refusals.*`). A host that published the package's translations publishes them again to get the new file.

- The old `createProjectAppUser()` made the app user a manager of its project. Nothing does that now: an app user holds the `app-user` role on named forms only, and has no access until a form is published and assigned.
- A token is read only through `ReadAppUserCredential`, which needs `appUsers.manage` with `Access::View`. A host that decides by ability should treat that as "may hand a device its credential".
- Nothing is assigned on ODK Central before a form is published (C6).

### New preconditions

| Code | Level | Meaning |
| --- | --- | --- |
| `central.http_timeouts` | Error | An `odk.http` value is not a whole number above zero, or `upload_timeout` or `get_attempts x timeout` is not below half of `operations.running_timeout` |
| `central.platform_project` | Error, in `odk-link:check` and when the project is first needed | `ODK_PLATFORM_PROJECT_ID` names a project the account cannot find, or one that is already an owner's |
| `central.sign_in` | Warning, in `odk-link:check` only | ODK Central could not be used with the configured account |

`odk-link:check` now makes up to two requests to ODK Central when it is configured.

### New failure codes and translations

`odk-link::operations.failures` gains `central_not_configured`, `central_unreachable`, `central_unavailable`, `central_authentication_failed`, `central_forbidden`, `central_not_found`, `central_conflict`, `central_rejected`, `central_unexpected_response`, `project_missing_on_central`, `project_archived` and `provisioning_busy`. Re-publish or extend a published translation file. Failures that are ODK Central's own state (unreachable, unavailable, sign-in refused, forbidden, unexpected response, not configured) notify once for the whole platform, not once per item.

### New action

`Actions\EnsureProject::handle(Actor $by, ?Model $owner = null): Project`. It needs `forms.deploy` with Change at the owner's scope, or `templates.manage` with Change at platform scope when no owner is named. It throws `MissingPrecondition`, `OwnerInactive`, `Exceptions\ProvisioningRefused` or `Exceptions\CentralRequestFailed`.

### Steps

1. Replace any use of `OdkLinkService` and `OdkCentralRequestException`.
2. Remove any reading of `TemplateImportCompleted::$centralChecked`, of the issue `central_check_skipped` and of `context.report.central_checked`.
3. Set the ODK Central variables on every environment that imports, then run `php artisan odk-link:check`.
4. In host tests that import a workbook, bind a `Central\WorkbookChecker` that passes, or fake ODK Central.

## Part C, milestone C6a: builds

C6a adds the build of a form: an immutable record with its XLSForm workbook and files. Nothing is removed or renamed. Deploying and publishing a build follow in C6b.

### New contract

`Contracts\ChoiceListCsvProvider` (`csvFor(ChoiceListCsvRequest $request): ?ChoiceListCsv`), named in `odk-link.contracts.choice_list_csv`. `null` selects `Forms\Build\DefaultChoiceListCsv`. A class named there that does not implement the contract is the start-up error `contract.choice_list_csv`.

### New config keys

| Key | Default | Purpose |
| --- | --- | --- |
| `contracts.choice_list_csv` | `null` | The host's provider of the table behind a choice-list CSV |
| `attachments.max_file_kilobytes` | `10240` | The largest file `SetAttachmentFile` stores |

Each key is read with its default, so a `config/odk-link.php` published before C6 keeps working; add the keys to change them.

### New actions

| Action | Ability |
| --- | --- |
| `Actions\SetAttachmentFile::handle(Actor $by, TemplateAttachment $attachment, string $path, string $originalName): TemplateAttachment` | `templates.manage`, Change, on the template |
| `Actions\SetAttachmentChoiceList::handle(Actor $by, TemplateAttachment $attachment, ChoiceList $list): TemplateAttachment` | `templates.manage`, Change, on the template |
| `Actions\ReadFormState::handle(Actor $by, Form $form): Forms\FormState` | `forms.manage`, View |
| `Actions\DownloadBuildFile::handle(Actor $by, FormBuild $build, ?string $attachment = null): StreamedResponse` | `forms.deploy`, View, on the build's form |

### Behaviour to know about

- `MarkFormsStale` gains `consume()` and `restore()`, which belong to the build, and the reasons `ATTACHMENT` and `HOST_DATA`. A host whose CSV provider reads its own data calls `forForms($ids, MarkFormsStale::HOST_DATA)` when that data changes.
- `Forms\ProblemCode` gains `AttachmentSourceUnavailable` and `ChoiceListCsvInvalid`, both blocking. A `match` over the enum needs the two arms.
- `Enums\BuildStep::isBefore()` is new. `Imports\Template\Canonical::json()` is new.
- `Events\BuildingForm` is defined here and dispatched from C6b.

### New failure codes and translations

`odk-link::operations.failures` gains `form_invalid` and `build_inputs_changed`. `odk-link::forms.problems` gains `attachment_source_unavailable` and `choice_list_csv_invalid`, and `odk-link::forms.attachment_upload` (`unreadable`, `too_large`) is new. Re-publish or extend a published translation file.

### Steps

1. Supply every file a template's workbook names with `SetAttachmentFile` or `SetAttachmentChoiceList`; a form whose questions use a file that was not supplied cannot be built.
2. If a choice-list CSV should come from your own data, implement `ChoiceListCsvProvider`, name it in `odk-link.contracts.choice_list_csv` and run `php artisan odk-link:check`.

## Part C, milestone C6b: deploy and publish

C6b sends a build to ODK Central as a draft and publishes it. Nothing public is removed or renamed.

### New actions

| Action | Ability |
| --- | --- |
| `Actions\DeployDraft::handle(Actor $by, Form $form): Operation` | `forms.deploy`, Change |
| `Actions\PublishForm::handle(Actor $by, Form $form): Operation` | `forms.publish`, Change |
| `Actions\DeployOwnerDrafts::handle(Actor $by, Model&FormOwner $owner, bool $onlyChanged = true): DraftBatchResult` | `forms.deploy`, Change, on the owner |
| `Actions\DeployTemplateDrafts::handle(Actor $by, Template $template, bool $onlyChanged = true): DraftBatchResult` | `templates.publish`, Change, on the template; then `forms.deploy`, Change, asked per form, and refused forms are returned in `denied` |
| `Actions\ReadDraftCredential::handle(Actor $by, Form $form): Central\DraftCredential` | `forms.deploy`, View |

The old `app:update-xlsform-drafts` command has no successor: call `DeployOwnerDrafts` or `DeployTemplateDrafts`.

### Behaviour to know about

- `Events\BuildingForm` is now dispatched, synchronously, by the deploy and publish jobs. A queued listener runs too late; a listener that throws fails the run.
- `Events\FormDraftDeployed` and `Events\FormPublished` are new, dispatched after commit. `OperationNotifier` receives two new notification ids, `form_draft_deployed` and `form_published`.
- `Actions\DeleteForm` now calls ODK Central for a form that was deployed: one read before the delete (it refuses with the new blocker `submissions_on_central`, and deletes nothing when ODK Central cannot be asked) and one delete after the local commit. Its constructor gained a parameter; resolve it from the container.
- `Operations\Redactor` also removes the token of a `/v1/test/<token>` address.
- The queue worker that runs operations must reach ODK Central, and `APP_KEY` must be set: the draft token is stored encrypted.

### New failure codes and translations

`odk-link::operations.failures` gains `building_form_hook_failed`, `form_rejected_by_central`, `attachment_not_supplied`, `version_conflict` and `form_closed`. `odk-link::operations.notifications` gains `draft_deployed_title`, `draft_deployed_body`, `draft_deployed_unchanged`, `draft_deployed_warnings`, `form_published_title` and `form_published_body`. `odk-link::forms.refusals` gains `form_closed` and `draft_not_current`. `odk-link::deletion.blockers` gains `submissions_on_central`. Re-publish or extend a published translation file.

### Steps

1. Give each owner its shared app user (`EnsureAppUser`) before the first publish if devices should reach the form at once; a publish grants access to the app users that exist.
2. Replace any call that deployed or published a form with `DeployDraft` and `PublishForm`, and show progress from `Forms\FormState`.
3. Make sure no `BuildingForm` listener is queued.
