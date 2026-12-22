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
- **Files are stored on one disk**, `config('odk-link.storage.disk')`, falling back to `local`, never on the media library's default disk. The key, its validation and the download route arrive in C2b; `storage.xlsforms` and `storage.media` are no longer read.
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

