# CLAUDE.md

# Guidelines

The project working patterns are included from the root [CLAUDE.md](../../CLAUDE.md) (`.claude/` lives at the monorepo root, not in this package).

# Project-Specific:

## Commands

```bash
composer analyse                    # PHPStan / Larastan (level 4, scans src + database). New errors must be fixed, not added to phpstan-baseline.neon
```

## State

Part C milestone C2a removed everything bound to the old schema (models, migrations, jobs, imports, exports, events, listeners, commands and the guest route) and replaced it with the new schema and its Eloquent layer: 28 migrations create the 27 `odk_` tables, each with a model and a factory. C2b added the host API below. C2c added operations and the deletion guards. C3a added the pure workbook layer (`Imports\Workbook`), `Actions\InspectTemplateWorkbook` and the queue `retry_after` check. C3b added the import: `Actions\CreateTemplate`, `Actions\ImportTemplate`, `Jobs\ImportTemplateJob` and `Imports\Template`. C3c added distribution and forms: `Actions\SetModuleSettings`, `SetChoiceListSettings`, `DistributeTemplate`, `CreateForm`, `WithdrawTemplate`, `SyncFormWithTemplate`, the real `FormModuleSynchroniser` and `Support\MarkFormsStale`. C4a added the owner's changes to its form and form resolution: `Forms\` (`OwnerContent`, `FormResolver`, `FormValidator`) and the actions `SetFormModules`, `AddOwnerChoice`, `UpdateOwnerChoice`, `DeleteOwnerChoice`, `HideChoice`, `UnhideChoice`, `SetOwnerLanguages`, `SetOwnerText`, `ResolveFormDefinition` and `ValidateFormDefinition`. C4b added an owner's replacements, own modules, questions and lists (`CopyModuleForOwner`, `ReplaceModule`, `ImportModuleReplacement`, `DiscardReplacement`, `ConfirmReplacement`, `CreateOwnerModule`, `UpdateOwnerModule`, `DeleteOwnerModule`, `AddOwnerQuestion`, `UpdateOwnerQuestion`, `DeleteOwnerQuestion`, `CreateOwnerChoiceList`, `DeleteOwnerChoiceList`) and `SetDataMapping`. C4 is complete. C5a added the ODK Central client (`Central\`), the workbook check on ODK Central, and an owner's project there (`Actions\EnsureProject`). C5b added app users and form access: `Central\AppUserProvisioner`, `Central\FormAccess` and the actions `EnsureAppUser`, `CreateEnumeratorAppUser`, `SetAppUserForms`, `RevokeAppUser` and `ReadAppUserCredential`. C5 is complete, proved against the fake and, for what a running server can show, against a real ODK Central v2026.3.1 (the reference app's `tests/Central`, 20 tests). C6a added builds: `Forms\Build\` (`FormBuilder`, `BuildInputs`, `ManifestBuilder`, `XlsformWriter`, `AttachmentCollector`, `OwnerDataStructures`, `BuildFiles`, `BuildProgress`), `Forms\FormState`, the `Contracts\ChoiceListCsvProvider` contract and the actions `SetAttachmentFile`, `SetAttachmentChoiceList`, `ReadFormState` and `DownloadBuildFile`. A build can be made and stored; nothing sends one to ODK Central until C6b (`DeployDraft`, `PublishForm`), so no action or job calls `FormBuilder` yet. The import is the only feature that starts an operation: the other actions are `DownloadFile`, `InstallLanguages`, `DeleteTemplate`, `DeleteForm`, `InspectTemplateWorkbook`, `CreateTemplate` and `ImportTemplate`. The rebuild (import, deploy, pull, export) is tracked in the [Part C plan](../../docs/plans/2026-12-01-part-c-redesign.md), the [C2 implementation design](../../docs/plans/2026-12-21-part-c-c2-implementation.md), the [C3 implementation design](../../docs/plans/2026-12-21-part-c-c3-implementation.md), the [C4 implementation design](../../docs/plans/2026-12-22-part-c-c4-implementation.md), the [C5 implementation design](../../docs/plans/2026-12-22-part-c-c5-implementation.md) and the [C6 implementation design](../../docs/plans/2026-12-22-part-c-c6-implementation.md). Removed and renamed public API is listed in [UPGRADING.md](UPGRADING.md).

## Configuration & host-app contract

All behaviour is driven by [config/odk-link.php](config/odk-link.php) (env-backed). The package does **not** ship the form-owner or user models — the host app supplies them:

- `ODK_FORM_OWNER_MODEL` (no package default) — the tenant/owner model. It **must** implement `FormOwner` (`isActiveOwner()`, `receivesTemplate(Template)`, `ownerName()`). No package trait is needed.
- `ODK_USER_MODEL` (no package default) — an Eloquent model implementing `PlatformUser`, normally using Laravel `Notifiable`.
- `ODK_URL`, `ODK_USERNAME`, `ODK_PASSWORD`, `ODK_PLATFORM_PROJECT_ID` — the single "platform" account on ODK Central. There is no `odk.base_endpoint`: `Central\CentralConnection` derives `{url}/v1`. `ODK_PROJECT_PREFIX` (`odk.project_prefix`, default `app.name`) starts the name of every project the package creates; `odk.http.*` holds the request limits. See "Central (C5)".
- `ODK_LINK_DISK` (`storage.disk`, default `local`) — the one private disk.
- `contracts.authorizer`, `contracts.submission_processor`, `contracts.administrators` and `contracts.operation_notifier` resolve container-injected host services through `Support\ConfiguredContracts`. A `null` value selects the default; `operation_notifier` ships as `null` so the Filament package can supply its notifier. There is no ambient current owner.
- `mergeConfigFrom` merges at the top level only, so a host's published `contracts`, `storage` or `routes` block replaces the package's whole block. Read a key that may be missing with its default (`config('odk-link.routes.prefix', 'odk-link')`), and never make a missing key mean "allow".

`getCommands()` and `getMigrations()` in `OdkLinkCoreServiceProvider` are literal lists (`odk-link:install-languages`, `odk-link:check`, `odk-link:close-expired-operations`; `odk-link:install` comes from `hasInstallCommand()`). When adding a migration or command, add both the file and its entry, and update `tests/Unit/Console/CommandListTest.php`. The provider registers one route file, three listeners (`Listeners\SendOperationFailureNotification` and `AnnounceTemplateImportFailure` on `Events\OperationFailed`, `SendTemplateImportCompletedNotification` on `Events\TemplateImportCompleted`), the `odk-link` translation namespace (`resources/lang`) and the sweeper schedule, and must not query a model in `register`/`boot`. Nested config (`operations.*`, `notifications.*`, `import.*`) is always read with its default.

## Host API (C2b)

The specification is section 4 of the [C2 implementation design](../../docs/plans/2026-12-21-part-c-c2-implementation.md#4-host-api-c2b).

**Contracts** (`Contracts\`): `FormOwner`, `PlatformUser`, `OdkLinkAuthorizer`, `SubmissionProcessor`, `AdministratorResolver` (`administrators()`), `OperationNotifier`. Defaults: `Authorization\DenyAllAuthorizer`, `Support\NullSubmissionProcessor`, `Support\NoAdministrators`, `Support\NullOperationNotifier`.

**Authorisation** (`Authorization\`):

- `AccessGate::authorize()` / `allows(Actor $actor, Ability $ability, Access $access, ?Model $subject = null, ?owner = null)` is the single entry point. Every action, job, route and screen calls it; nothing calls the authoriser directly and nothing decides access on its own.
- Order: derive the owner from the subject (`Owned::ownerId()`, or the subject itself when it is the owner model); a differing named owner throws `OwnerMismatch`; `Change` on an inactive owner throws `OwnerInactive` (`allows()` returns false for it, but still throws on a mismatch); a system actor is then allowed; otherwise the host's `OdkLinkAuthorizer` answers an `AccessRequest`.
- A named owner is used only with no subject, or with a shared subject (`ownerId()` null) when that owner's content on it is touched. Pass the subject whenever there is a row. A subject that is neither `Owned` nor the owner model throws `InvalidArgumentException`: it is never treated as shared.
- The gate keeps no state. A platform-scope answer (`owner === null`) is never reused for an owner.
- `Actor::user($user)` and `Actor::system('reason')`; read the user with `platformUser()`. Never build a system actor from request input.
- `Ability` has fourteen cases; `OperationType::ability()` maps a run to the ability that starts, retries and views it.
- `AccessDenied` extends Laravel's `AuthorizationException`; `OwnerMismatch` and `OwnerInactive` extend `AccessDenied`. Their messages reach the user in the 403, so they name no id.
- `GateAuthorizer` is opt-in (a host `Gate::before` would grant everything through it). Never make it the default.

**Validation** (`Host\`):

- `HostConfiguration::problems()` / `assertValid()` is static and database-free, and collects every problem as a `Precondition` (code, message, level). Codes and messages are the table in section 4.3 and are asserted one by one in `tests/Unit/Host/HostConfigurationTest.php`: change the document, the code and the test together.
- The provider calls `assertValid()` in `packageBooted()` outside the console only. Console boot must never throw: `composer dump-autoload` runs `testbench package:discover` on an unconfigured skeleton. Every package command (except `odk-link:check`, which prints), every package migration (through `Database\HostTables`) and, from C2c, `OperationJob::handle()` call `assertValid()` themselves.
- `HostEnvironment::problems()` holds the checks that need the database or services and is run only by `odk-link:check`. Its queue check compares the `retry_after` of the operations connection with `OperationJob::timeoutSeconds()`, the one place that formula lives; both of its codes are warnings (`tests/Unit/Host/QueueRetryAfterTest.php`). Its named constructors (`noLanguages()`, …) are for `Exceptions\MissingPrecondition`, which a runtime action throws with the same code and message.
- A message in `src/` may not contain a host class name such as `App\…` (shipping-boundary test).

**Languages**: `Actions\InstallLanguages` (used by `odk-link:install-languages`) reads `resources/data/languages.php` and `languages.additional`, canonicalises tags with `Support\LanguageTag` and inserts with `insertOrIgnore`. Nothing else seeds a table.

**Files**:

- `Support\OdkLinkStorage::disk()` is the only source of a disk name. It throws `MissingPrecondition` for a missing or public disk; there is no fallback.
- `Actions\DownloadFile::handle(Actor $by, Media $media)` is the only way a file leaves the disk. `Http\Controllers\DownloadFileController` (route `odk-link.files.download` in `routes/odk-link.php`, registered when `routes.enabled`) is a thin wrapper that also refuses a guest itself. A new media collection needs a row in `DownloadFile::COLLECTIONS`, an arm in `abilityAndSubject()` and a case in `tests/Support/StoredFiles.php`.
- No `getUrl()`, `getTemporaryUrl()` or similar anywhere in shipping code (`tests/Architecture/PrivateFilesTest.php`).

**Tests for anything guarded**: bind `tests/Support/GrantTable.php` (`GrantTable::install()->grant($user, $abilities, $access, $owner)`) as the host authoriser, and call `expectGuarded($call, $ability, $subject, $access)` from `tests/Support/GuardedActionExpectations.php` once per action. The test `Team` is inactive when `archived_at` is set (`Team::factory()->inactive()`). `odk-link.routes` is read at boot: a test of other values needs its own test case (`tests/Routing`).

**PHPStan**: `parseModelCastsMethod: true` makes Larastan read `casts()`, so `$operation->type` is an `OperationType`.

## Operations (C2c)

The specification is section 5 of the [C2 implementation design](../../docs/plans/2026-12-21-part-c-c2-implementation.md).

- `Operations\Operations` is the only writer of `odk_operations`: `start`, `claim`, `share`, `checkpoint`, `increment`, `write`, `complete`, `fail`, `abandon`, `closeExpired`, `active`, `latest`. Nothing else inserts, updates or `forceFill`s an operation.
- The lock is the unique key over `(subject_type, subject_id, active_lock)`. `start()` authorises (`OperationType::ability()`, `Access::Change`), closes an expired holder, inserts, and maps a duplicate key or lock-wait timeout to `OperationAlreadyRunning`. The holder is read with `lockForUpdate()`: a plain read inside a REPEATABLE READ transaction can miss a holder committed after the snapshot.
- Every state change is one guarded raw `UPDATE` that names the expected status and `lock_version` and bumps it; zero rows affected means the worker lost the run (`OperationSuperseded`). Do not replace these with model saves. Times are bound from the application clock, never `NOW()`, so tests can travel.
- Dispatch and the caller's success event go through `Connection::afterCommit()`; `OperationFailed` is `ShouldDispatchAfterCommit`. A job is never dispatched from inside an open transaction.
- A feature job extends `Operations\OperationJob` and implements `run(OperationHandle $handle)` (and `shared()` for fan-out jobs). It carries ids only. Domain writes go inside `Operations::write($handle, fn () => …)`, which re-checks the claim in the same transaction. Finish with `complete($handle, $event)`; throw to fail. Never catch `OperationSuperseded`.
- A failure is an `Operations\OperationFailure` (code, params, exception). Its user message is `odk-link::operations.failures.{code}`, falling back to `unexpected`: add the translation with a new code. Anything stored in `errors` or logged goes through `Operations\Redactor` first. No exception message reaches a notification.
- `Listeners\SendOperationFailureNotification` decides the recipients first, then claims `notified_at` with one guarded update that applies the repeat rule (same `cause_key`, no later success of the subject, inside `notifications.repeat_after`), then sends. It never throws.
- Tests: `tests/Support/OperationHelpers.php` (`operations()`, `startOperation()`, `claimedOperation()`, `failOperation()`), `TestOperationJob`, `CapturingNotifier::install(...$admins)`. A test that needs real commits (`ConcurrentStartTest`) uses `WithoutWrappingTransaction` and must delete what it committed.

## Template import (C3)

The specification is the [C3 implementation design](../../docs/plans/2026-12-21-part-c-c3-implementation.md); its "Decisions" and "As built" blocks override its body. C3a (reading and checking a workbook), C3b (storing it) and C3c (distribution and forms) are built. C3 is complete.

**The workbook layer** (`Imports\Workbook`) is pure: no model, no query, no facade, no container (`tests/ArchTest.php`). The one input from the database, the installed language tags, is passed in. The limits are constructor arguments of the reader; the action reads the config.

- `WorkbookReader::read($path): RawWorkbook` uses PhpSpreadsheet's `Xlsx` reader directly, values only. Never Laravel Excel's import concerns for a workbook (they slug headers and follow the host's `config/excel.php`), never `IOFactory::load()`, never `getCalculatedValue()` or `getFormattedValue()`. It never throws for a bad file: that is a `file_unreadable` issue. The file is untrusted: the reader opens only a zip, caps what one zip member may expand to (`MAX_MEMBER_BYTES`, set explicitly because PhpSpreadsheet derives its own cap from `memory_limit`), and checks `max_rows` from a streamed row count before loading a cell.
- `CellValue::normalise()` is the only place a cell becomes a value. Blank is `null`; `'0'` is a value. No truthiness test on a cell anywhere.
- `WorkbookParser::parse(RawWorkbook, $installedTags): ParsedWorkbook` gives the columns their meaning: modules, rows with their `path`, closing rows named `__end:{opener}`, lists, choices with their `filterKey`, text by language, attachment references, repeats, and each module's `contentHash`. It reports what stops it reading a column (headers, languages). Rows with a blank module cell are kept in a module with key `''`, and choices with a blank list in a list named `''`, so the validator can report them; nothing after validation sees those.
- `WorkbookValidator::validate(ParsedWorkbook): IssueBag` holds every rule over the content. It collects all issues, one per subject with every affected row in `rows`, and returns its own; merge them with `$workbook->issues` (reader and parser).
- A header is matched on `RawHeader::$matched` (trimmed, lower case) and stored or reported as `$original`.

**Adding an issue code**: a case in `IssueCode` with its severity, its sentence in `resources/lang/en/import.php`, its row in the table of section 3.1 of the design and in the README, and a test of the rule that raises it. Raise it with `IssueCode::X->issue(sheet, row, column, params)`, never `new WorkbookIssue('…')` (`IssueTranslationsTest` holds code, sentence and use together). Each malformed fixture must still return exactly its own code (`WorkbookValidatorTest`).

**`Actions\InspectTemplateWorkbook`** authorises (`templates.manage`, `Change`), reads the installed tags (its one query), refuses a bad upload with `Exceptions\InvalidWorkbookUpload` (`WorkbookUpload::assertAcceptable()`, which the import action reuses), then reads, parses and validates. It writes nothing.

**Tests**: `tests/Support/WorkbookBuilder.php` builds a workbook in a temporary file (`WorkbookBuilder::small()` is the valid one), `WorkbookEditor` changes a copy of a fixture, and `tests/Support/WorkbookHelpers.php` has `workbookPath()`, `parseWorkbook()`, `workbookIssues()`, `workbookErrorCodes()` and `workbookIssue()`. The workbook tests install no language: they pass the tags.

**The import (C3b)**

- `Actions\ImportTemplate` validates the user's class, authorises, refuses a bad upload, refuses early when a run is active, creates the revision in a short transaction of its own (number = max + 1 under `Support\TemplateLock::exclusive()`), stores the file outside any transaction, then calls `Operations::start()` whose `$within` only takes the template lock and confirms the revision is still waiting. If `start()` refuses, the revision and its file are deleted; if dispatch fails the run exists and its revision stays. `WorkbookUpload::$originalName` is untrusted: it is cleaned for `original_filename` and never names the stored file (`template-{id}-r{n}.xlsx`).
- `Jobs\ImportTemplateJob` checkpoints `reading`, `validating`, `validated`, `checking_with_central`, `applying`, `applied`. Reading, validating and the Central check happen outside any transaction. Everything that changes the template is inside one `Operations::write()`, which also calls `complete()`: a superseded worker's content rolls back with it. Never split that write, and never add a request to another server inside it.
- `Imports\Template\TemplateImporter::apply()` is the write order: template lock, `ExistingTemplateContent::load()`, `TemplateContentWriter::write()` (settings, lists, choices, modules, variants, rows, texts, attachments), `ImportPlan::possibleRenames()`, `TemplateSweeper::sweep()`, content hashes, `DefaultDataStructures::apply()`, `OwnerCollisions`, `FormModuleSynchroniser::sync($template)`, then `makeCurrent()` (`imported_at` and `current_revision_id`), the only place a revision becomes current.
- Base content only. `ExistingTemplateContent` loads rows with `owner_id IS NULL` under the template's own modules, variants and lists; the writer writes only to those ids; `TemplateSweeper` issues only `WHERE id IN (…)` over them (`tests/Architecture/ContentDeletionTest.php`). A base row an owner depends on is retired, not removed. The RESTRICT foreign keys make a mistake here fail the statement, not delete owner content.
- A row is compared in PHP (`Canonical::same()` for JSON) and written only when it differs. Inserts are bulk query-builder inserts with explicit timestamps; no model event is relied on. `RepeatImportTest` holds this: the same content twice changes no content row, `updated_at` included.
- `FormModuleSynchroniser` is an interface bound to `DatabaseFormModuleSynchroniser` (see "Distribution and forms"). `TemplateImporter::apply()` calls it after the collisions and then marks forms stale: every synced form when `$report->changed()`, otherwise only the forms that gained a module. `ImportTemplateJob::recordIdenticalUpload()` never reaches `apply()`, so an identical upload marks nothing. `NullFormModuleSynchroniser` is kept for tests that need an import with no form work.
- Changed texts are written by `TemplateContentWriter::updateTexts()`, one `CASE id` statement per 500. Do not put a per-row update back: `tests/Performance/LargeWorkbookImportTest.php` counts the queries.
- `Central\WorkbookChecker` is bound to `Central\CentralWorkbookChecker` (see "Central (C5)"). The job reads only the result's status: `Passed` goes on with the checker's warnings, `Rejected` fails with `workbook_rejected_by_central`, and `NotConfigured` or `Unavailable` fails with `central_check_unavailable` (global, `params.reason` is the status) before anything is written. No import goes on unchecked: the issue `central_check_skipped` and `TemplateImportCompleted::$centralChecked` are gone.
- A rule that needs the stored content (`variable_type_conflict`) throws `Exceptions\ImportRefused` inside the write; the job catches it after the rollback and fails the run with `workbook_invalid`.
- A new failure code needs a constant on the job, a sentence in `resources/lang/en/operations.php` and a row in `ImportTemplateJobTest`'s dataset.
- Tests: `tests/Support/ImportHelpers.php` has `prepareImports()` (fake disk, languages and a passing `FakeCentralWorkbookChecker`; call it in `beforeEach`), `importWorkbook($template, $path, $by)`, `importedTemplate($workbook, $attributes)`, `runImportJob()`, `importIssues($operation, $code)`, `contentSnapshot()`, `contentSnapshotWithoutPointer()`, `ownerContent()`, `baseModule()`, `baseList()`, `baseRow()`, `baseChoice()` and `spyOnWorkbookLoader()`. `tests/Support/Central/FakeCentralWorkbookChecker` scripts the checker. `ConcurrentImportTest` runs on two connections without the wrapping transaction and empties every table afterwards; a model remembers the connection it was loaded on, so load the template again on the second connection.

**Distribution and forms (C3c)**

- `Imports\Template\FormCreator::create(Template, owner)` is the one place a form is made, with no authorisation of its own: `CreateForm` (gate: `forms.manage`, `Change`, subject the template, owner the claimed owner) and `DistributeTemplate` (gate once: `templates.publish` on the template) both call it. Inside one transaction it takes `TemplateLock::shared()`, re-reads the template and decides in this order: private template for another owner (`OwnerMismatch`), inactive owner (`OwnerInactive`), `TemplateNotAvailable` `withdrawn`, `not_imported`, `not_eligible` (`receivesTemplate()`), existing form returned unchanged, else insert and seed one selection per current base module (`included = ! is_optional`). The privacy check is in the creator and not only at the gate, so no caller can skip it. Never add a deploy, an operation or a Central call here.
- `DatabaseFormModuleSynchroniser::sync(Template, ?forms)` must run inside a transaction whose caller holds the template lock (exclusive in an import, shared in `SyncFormWithTemplate`). It loads forms, their owners (one `whereKey`), the current base modules and the selections, and for each form of an active owner inserts the missing modules immediately after the nearest earlier template module the form has. It never deletes a selection, never changes `included` and never changes the relative order of existing selections; positions are renumbered 1..n only for forms that gained a row. Its query count does not depend on the number of forms. `FormSyncResult` has `synced`, `skippedInactive`, `inserted` and `gained` (ids).
- Every action that writes owner content under a template takes `TemplateLock::shared($template)` first, inside its transaction (`ConcurrentImportTest` holds this for `CreateForm` and `SyncFormWithTemplate`). An action that changes template rows (`SetModuleSettings`, `SetChoiceListSettings`, `WithdrawTemplate`) takes `exclusive()`. C4's owner actions follow the first rule.
- `Support\MarkFormsStale::forTemplate()` / `forForms()` is the only writer of `stale_since` and `stale_reason`. It writes only where `stale_since IS NULL` (the earliest change wins), returns the forms newly marked and leaves `updated_at` alone. Reasons: `TEMPLATE_IMPORT`, `MODULE_SETTINGS`. Only a build's snapshot clears the mark (`consume()`, see "Builds (C6)").
- `SetModuleSettings` refuses an owner's module and a replaceable-to-fixed change while owners have variants of the module; optional-to-mandatory re-includes the module in every form and marks those forms. `SetChoiceListSettings` refuses nothing beyond an owner's list: what C4 does with owner choices on a list whose permission is later turned off is C4's decision.
- A refusal a user can cause is `Exceptions\TemplateNotAvailable` or `Exceptions\ModuleSettingsRefused` with a reason constant and a sentence under `import.refusals` (`IssueTranslationsTest` holds reasons and sentences together).
- Tests: `tests/Support/ImportHelpers.php` also has `templateWithModules(['household', '?crops'])` (a factory template with an imported revision; `?` marks an optional module), `addTemplateModule()`, `selectionsOf($form)` (keys in order, `!key` when left out), `selectionsWithout()`, `ownerSelections()`, `ownerContentAnImportLeaves()` and `asIfTeamWereGone()`. `tests/Models/Team` has `Team::$receives` (a closure answering `receivesTemplate()`) and `Team::$askedToReceive`, both reset in `TestCase::setUp()`. `tests/Support/TwoConnections.php` has `openSecondConnection()`, `onSecondConnection()`, `pauseAfterWriting()` and `deleteCommittedRows()` for the tests that commit (`ConcurrentImportTest`, `WorkerCountTest`). `WorkbookBuilder::large()` builds the 400-question, four-language workbook of `tests/Performance/LargeWorkbookImportTest.php` (group `performance`, in the normal suite, about three seconds; `ODK_LINK_PRINT_PERFORMANCE=1 vendor/bin/pest --group=performance` prints the measurements).

## Owner content and form resolution (C4)

The specification is the [C4 implementation design](../../docs/plans/2026-12-22-part-c-c4-implementation.md). Its "As built" block overrides its body. C4 is complete.

**Changing an owner's content**

- Every action that changes what one owner's form is built from takes the `Form`, calls the gate with it, then does all its work inside `Forms\OwnerContent::change($form, $reason, fn (OwnerChange $change) => …)`. That call opens the transaction, takes `TemplateLock::shared()`, locks the form row, and marks the form stale when the closure called `$change->made()`. An action never opens its own transaction, takes the lock or marks a form itself (`tests/Architecture/OwnerContentLockTest.php` holds the list of actions: add a new one there).
- A row handed in by the caller is read again through `OwnerChange` (`list()`, `choice()`, `module()`, `variant()`, `row()`), which throws `OwnerMismatch` for a row that is gone, of another template or of another owner, before anything is read from it. Never trust the model instance the caller passed.
- Call `$change->made()` only when something the form is built from was written. The same values again write nothing and mark nothing; every action has a test of that. A JSON column is compared with `Imports\Template\Canonical::same()`, never `isDirty()`: MySQL reorders the keys of a stored JSON object.
- `SetOwnerLanguages` is the exception: languages belong to the owner, not to a form. It authorises with the owner named and no subject, takes no template lock and marks every form of the owner (`MarkFormsStale::forOwner()`).
- A refusal a user can cause is `Exceptions\OwnerContentRefused` with a reason constant and a sentence under `forms.refusals`. A refusal of whole content carries every reason in `problems` (`forContent()`). `FormValidatorTest` holds reasons and sentences together.
- `Forms\OwnerTextWriter::set()` is the only writer of an owner's text. It stores the hash of the template text it was written against (same language, else the template's default language); staleness is decided on read by comparing hashes. `null` removes the text, `''` is the owner's explicit blank.
- `MarkFormsStale` reasons added: `MODULE_SELECTION`, `MODULE_REPLACEMENT`, `OWNER_QUESTIONS`, `OWNER_CHOICES`, `HIDDEN_CHOICES`, `OWNER_TEXT`, `OWNER_LANGUAGES`, `DATA_MAPPING`.

**Replacements, own modules and questions (C4b)**

- `Forms\ModuleContent` is the whole content of one variant as a value: `list<ModuleRow>` in order, closing rows given as `end group` / `end repeat`. It derives paths, list and attachment names, reports every fault (`problems()`) and hashes by the recipe of `ParsedModule::hash()`, so a workbook's module, a host's content and a stored variant are comparable.
- `Forms\ModuleContentStore` is the only reader and writer of an owner's rows: `read($variant)` and `write($change, $variant, $content, $renames)`. A row whose name stays keeps its id and its text; the rest are inserted or removed with their text; nothing is written for a row or text already as given; `content_hash` is recomputed on every write. Every row action (`AddOwnerQuestion`, `UpdateOwnerQuestion`, `DeleteOwnerQuestion`) reads the content, changes the list and writes it back through the store, so one set of rules covers whole-content and single-row changes.
- `Forms\OwnerModules` holds the shared rules: `replaceable()` (live, the template's, `is_replaceable`), `own()`, `editable()` (the owner's and `managed_by = team`: host-managed content is changed only by `ReplaceModule` and `ImportModuleReplacement`), `replace()` and `assertNameFreeInForm()`. A structure row is never added or changed one at a time (`structure_row`).
- A replacement may not be left with no question (`replacement_empty`); an owner's own module may, and validation warns `module_empty`.
- A replacement records the template variant's `content_hash` as `base_content_hash` when it is made. An import never touches it. The resolver flags `baseChanged` when the two differ; `ConfirmReplacement` (keep, nothing marked) and `DiscardReplacement` are the two answers.
- `Events\ModuleReplacementChanged` (`created`, `changed`, `discarded`) is dispatched after commit, and never for a call that changed nothing.
- `Forms\OwnerLists` makes and removes an owner's own lists. `ImportModuleReplacement` makes the owner's list from the workbook only for a list name neither the template nor the owner has.
- `SetDataMapping` is a template action, not an owner one: `templates.manage` on the template, `TemplateLock::exclusive()`, its own transaction, `MarkFormsStale::forTemplate()`. It never creates variables: the build does (C6).

**Resolving and validating**

- `Forms\FormResolver::resolve(Form): FormDefinition` is the one reading of what a form is: languages, included modules with the content that stands for each (template, replacement or own), rows, lists with the owner's choices and hidden choices, text with its origin and staleness, settings, attachments and data mappings. It writes nothing and its query count does not depend on the size of the form. Everything in `Forms\Definition\` is a readonly value.
- `Forms\FormValidator::validate(FormDefinition): FormValidation` holds every rule over a resolved form. A problem is a `ProblemCode` (blocking or warning) with its sentence under `forms.problems`: a new code needs the case, the sentence, a row in section 8 of the design and a test of the rule.
- `Actions\ResolveFormDefinition` and `ValidateFormDefinition` are the guarded entry points (`forms.manage`, `Access::View`). C6 builds from the same definition; nothing else works out what a form contains.
- An owner's replacement is used only while the module is replaceable. A module with no variant resolves to nothing.
- Tests: `tests/Support/FormHelpers.php` has `asSystem()`, `formOf($template, $team)`, `resolveForm()`, `validateForm()`, `resolvedModules()`, `resolvedChoices()`, `resolvedText()`, `setOwnerText()`, `staleReasons()`, `clearStale()` and `ownerRows()` (a snapshot of every owner row, for "nothing was written").

## Central (C5)

The specification is the [C5 implementation design](../../docs/plans/2026-12-22-part-c-c5-implementation.md). Its "As built in C5a" and "As built in C5b" blocks override its body. C5 is complete: transport, the workbook check, projects, app users and form access. Every package test of it runs against `FakeOdkCentral`. The real-Central steps of section 9.5 are in `apps/reference/tests/Central` and passed on ODK Central v2026.3.1 on 2026-12-22; the design's "As verified on ODK Central" list says what the server showed and what it cannot show (a stopped or slow server, a lost answer, parallel first requests). When that list and the fake disagree, the fake is wrong.

**Transport**

- One request path. `Central\CentralClient` (`get`, `post`, `patch`, `delete`, `upload`) and `Central\CentralSessions` are the only classes that use `Http::` (`tests/Architecture/CentralTransportTest.php`), and only `Central\` builds a path of ODK Central. Add a call to ODK Central as a method of a typed endpoint (`ProjectsEndpoint`, `FormsEndpoint`, `AppUsersEndpoint`, `AssignmentsEndpoint`) that returns a value object (`RemoteProject`, `RemoteForm`, `RemoteAppUser`); never call the client from an action or a job.
- `CentralConnection::fromConfig()` is null while the URL, username or password is blank; `required()` throws `MissingPrecondition` (`central.url`, `central.credentials`). The container binding of `CentralConnection` is `required()`, so resolving `CentralClient` or an endpoint on an unconfigured host throws. A class that must be constructible on such a host (`ProjectProvisioner`, `CentralWorkbookChecker`) resolves its endpoint with `app()` when it is about to send, not in its constructor.
- The rules live in `Central\CentralExchange`: a `GET` (and the sign-in) is sent up to `odk.http.get_attempts` times after a connection failure, 408, 502, 503, 504 or a 429 asking for five seconds or less; every other request is sent once. A 401 signs in again once and repeats the request, whatever the method. Every request has a connect and a total timeout (`Central\CentralTimeouts`; `upload()` uses the longer one).
- Every failure is `Exceptions\CentralRequestFailed` with a `Central\CentralFailure` (the nine `central_*` codes), the method, the redacted path, the status and ODK Central's own code and message. `outcomeUnknown` is true for a write that got no answer, a 408 or a 5xx: the caller must read before it writes again, and never repeats the write blindly. The code is kept as text (`'409.3'`): compare with `isNotFound()` and `isAlreadyExists()`.
- An endpoint swallows a status only where the design names it: `find()` and `draft()` return null, and `delete()`, `revoke()` and `unassign()` return, for ODK Central's own `404.1`; `assign()` returns for `409.3`. A 404 without that code (a proxy) is a failure.
- No secret in an exception or a log. The client redacts the path and ODK Central's message with the session token, the password and the username as extra secrets, logs one `ODK Central request failed` warning per failure, and does not attach the transport exception (its message carries the URL and query string). Do not log a request or a response body.
- The session token is cached encrypted under `odk-link:central:session:{connection key}`, so a token is never used for another server or account. `OperationFailure::fromThrowable()` keeps the code of a `CentralRequestFailed`, a `ProvisioningRefused` and a Central `MissingPrecondition`.

**Workbook check**

- `CentralWorkbookChecker` ensures the platform's project, writes a copy of the workbook whose settings name the template's check form (`CheckCopy`: `form_id` is `odk_templates.central_form_id`, version `check`), then replaces the draft of that form or creates it with `publish=false&ignoreWarnings=false`. The check form is never published. `400.15` is `Rejected`, `400.16` is `Passed` with one `central_warning` per warning, everything else is `Unavailable`. The upload is sent once.

**Projects**

- `Central\ProjectProvisioner::ensure(?Model $owner)` does no authorisation; `Actions\EnsureProject` is the guarded entry (`forms.deploy` at the owner, `templates.manage` at platform scope for owner key 0). It is an ensure: a recorded project is only confirmed (`project_missing_on_central`, `project_archived`), and nothing on ODK Central is recreated or deleted.
- A project ODK Central made that was not recorded is found by its marker, the last line of its description (`ProjectIdentity::marker()`, an HMAC under `app.key`), and adopted. Changing `APP_KEY` orphans that recognition, not the recorded ids.
- `Support\ProvisioningLock` is a MySQL named lock per owner, not a transaction: requests are made while it is held. The guarantee is the unique keys of `odk_projects` and the guarded `UPDATE … WHERE central_project_id IS NULL`. Nothing in C5 holds a database transaction across a request, and creating an owner calls nothing.
- `odk-link:check` signs in with the configured account (`central.sign_in`, warning) and reads `ODK_PLATFORM_PROJECT_ID` (`central.platform_project`, error). `HostConfiguration` reports `central.http_timeouts`. A test that runs the check with ODK Central configured needs `(new FakeOdkCentral)->hasProject(1)->fake()`.

**App users and form access (C5b)**

- `Central\AppUserProvisioner` does no authorisation; the actions are the guarded entries (`appUsers.manage`: `Change` at the owner for `EnsureAppUser` and `CreateEnumeratorAppUser`, `Change` on the `AppUser` for `SetAppUserForms` and `RevokeAppUser`, `View` on it for `ReadAppUserCredential`). `shared($owner)` gives the one live shared app user of the owner's project (`scope = owner`, unique `shared_key`), `enumerator($owner, $name, $forms)` makes one per display name, `revoke($appUser)` ends one. Each ensures the project first and runs under the owner's `ProvisioningLock`.
- A row with no `central_id` is unfinished. An app user ODK Central made that was not recorded is found again by its display name among the listed app users whose id no row of the project holds (the highest id), and adopted with the token the list gives. That is why a display name is unique among the live app users of a project: the check is in `AppUserProvisioner::enumeratorRow()`, under the lock, not a database key. The store is a guarded `UPDATE … WHERE central_id IS NULL`.
- A recorded shared app user that ODK Central no longer lists, or lists without a token ("Revoke access" there ends the session and keeps the app user), is stamped revoked and replaced. An app user without a token is never adopted.
- **No role on a project, ever.** `AssignmentsEndpoint` has no role parameter and only form routes: the role is the system name `app-user` on one form. Do not add a project-level assignment or a role argument (`EndpointsTest` holds the method list).
- `Central\FormAccess` is the one place an assignment is made or removed. `sync($form)` returns `notPublished()` with no request while `published_build_id` is null; otherwise it adds the shared app user's row for the form, reads ODK Central's assignments, assigns each live finished app user that has a row and is missing, stamps `central_assigned_at` with a guarded update, and unassigns an actor the project knows and no longer wants. An actor the platform does not know is left and logged. `withdraw($appUser, $form)` unassigns first and deletes the row second. Both hold the owner's provisioning lock; neither may be called inside a transaction. C6's publish calls `sync()` as its access step.
- The rows of `odk_app_user_forms` are the intent; ODK Central follows. A shared app user has a row for every form of its owner (added by `EnsureAppUser` and by `sync()`), an enumerator only for the forms named. `SetAppUserForms` refuses the shared app user (`shared_has_every_form`).
- `RevokeAppUser` is ODK Central first (`DELETE …/app-users/{id}`, 404 is done), then one short transaction: `revoked_at`, the token cleared, the form rows deleted. Never reverse the order. An unfinished row is looked for by name and what ODK Central has for it is deleted too.
- **The token is a secret.** `->token` is read only in `Central\` and in `Actions\ReadAppUserCredential` (`tests/Architecture/AppUserTokenTest.php`). It is written through the model's `encrypted` cast, never logged, never put in an exception, an event or an array. `RemoteAppUser` and `AppUserCredential` have no `toArray()`, JSON or string form. Log ids only.
- `ReadAppUserCredential` returns a `Central\AppUserCredential`: `serverUrl()` (`{url}/v1/key/{token}/projects/{id}`), `collectSettings()` and `qrPayload()` (the settings as JSON, zlib-compressed, base64). It asks nothing of ODK Central and refuses a revoked or unfinished app user (`not_available`). Drawing the QR image is the UI's.
- A refusal a user can cause is `Exceptions\AppUserRefused` with a reason constant and a sentence under `access.refusals` (`resources/lang/en/access.php`); `Unit/Central/AccessTranslationsTest` holds reasons and sentences together. A new reason needs the constant, its entry in `Reasons` and the sentence.

**Tests**

- `tests/Support/AccessHelpers.php` has `projectOnCentral($team)`, `accessForm($central, $project, $xmlFormId, published:)` (a form with a published build here and a published form on the fake), `finishedAppUser()`, `appUserLeftOnCentral()` (what a call that stopped after its `POST` leaves), `wantAccess()`, `assignedOnCentral()`, `appUsersOnCentral()`, `formsWantedFor()` and `centralRequestsDuring($central, $work)`. The fake's `endAppUserSession($actorId)` stands for "Revoke access" on ODK Central (recorded: the app user stays listed, with a null token).
- `tests/TestCase.php` calls `Http::preventStrayRequests()`: a test that reaches ODK Central fakes it with `FakeOdkCentral`. The fake gained `loseAnswerOf()` (handles the request, then fails the connection), `duringNext()` (runs a callback while a request is in flight), `answerNext()` (a raw body and headers), `failNext(details:)` and the assignments-by-role route. It does not convert workbooks: inject `problem-400.15` or `problem-400.16`.
- The C5 fixtures in `tests/fixtures/central` (`session`, `success`, `project`, `project-read`, `projects-list`, `app-user`, `app-users-list`, `form-assignments`, `form-assignments-by-role`, `form-draft`, `problem-409.3`, `problem-400.15`, `problem-400.16`, `problem-403.1`) are recorded from ODK Central v2026.3.1, with synthetic values. A project has three bodies (created with `acteeId`, listed with `verbs`, read with neither) and `archived` is null until it is archived; a new app user is answered with `csrf` and `expiresAt`; 409.3 names its `table`; a form that has only a draft describes itself as that draft.
- `template-v1.xlsx` and `template-v2.xlsx` carry `allow_choice_duplicates: yes`: ODK Central refuses a choice name a list has twice, which these have once per region, without it. On ODK Central the workbook passes with one warning, about the regional language `fr-SN`.

## Builds (C6)

The specification is the [C6 implementation design](../../docs/plans/2026-12-22-part-c-c6-implementation.md). Its "As built in C6a" block overrides its body. C6a is built: making and storing a build, the attachment actions and `FormState`. C6b (the draft on ODK Central, publishing, the deploy and publish jobs, their events) is not, so nothing in `src` calls `FormBuilder`, `BuildFiles` or `BuildProgress` yet.

**The snapshot**

- A build is an immutable `odk_form_builds` row: the manifest and the mapping it was made from, their two hashes, a number and the version ODK Central will see. `Forms\Build\FormBuilder::snapshot(Form $form, ?int $requestedBy): BuildSnapshot` is the only place a row is made, and `Forms\Build\BuildProgress` the only writer of `step`, `progress`, `schema`, `deployed_at` and `published_at` (`tests/Architecture/BuildWritesTest.php`). Never save a `FormBuild` anywhere else.
- `snapshot()` authorises nothing, reads no file and makes no request. It throws `LogicException` outside a transaction. Inside one it takes the template row with a shared lock, `TemplateLock::shared()`, then the form row `FOR UPDATE`, in that order, and only then resolves: call it before the transaction has made any plain `SELECT`, or the transaction's view of the database is older than the locks and a change that committed in between is missed.
- The order is: resolve, `OwnerDataStructures::ensure()` (resolve again when it wrote), collect attachments, validate, hash, find or insert, `MarkFormsStale::consume()`. A blocking problem throws `Exceptions\BuildRefused` (`form_invalid`, with the `FormValidation`) and the caller's transaction rolls back everything, the owner's new variables and the consumed mark included.
- Reuse is by hash, in this order: the draft build, the pending build (the newest of the form, when it has no `deployed_at`), the published build. An older build is never found again, because ODK Central refuses a version it has already published. `BuildSnapshot::$reused` says which happened; `$consumedStale` is the mark that was taken, for the run to put back with `MarkFormsStale::restore()` when it fails.
- `BuildVersion::next($number)` is `YmdHis.number` in UTC. The number is per form, from one.

**Hashes and the manifest**

- `ManifestBuilder::build()` turns a `FormDefinition` and its attachments into the manifest (`manifest`, `form`, `languages`, `default_language`, `settings`, `modules`, `rows`, `choice_lists`, `attachments`, `warnings`). `XlsformWriter` writes the workbook from the manifest alone, with no query, so a stored build can always be written again.
- `BuildInputs::inputHashOf()` hashes the parts of the manifest that reach ODK Central: the form's Central id and title, languages in order, settings, rows, lists, and each attachment's name and SHA-256. It leaves out every database id, the revision, module keys, origins, the hidden choices and the warnings, so an identical re-import and an owner's copy of the template's content hash alike. `mappingHashOf()` hashes the mapping alone, so a mapping-only change is a new build with the same input hash.
- Anything hashed goes through `Imports\Template\Canonical::json()` (keys sorted). MySQL reorders the keys of a stored JSON object: `inputHashOf($build->manifest)` on a manifest read back from its column gives the stored hash only because of that. Never hash a `json_encode()` of a value read from a JSON column.
- A blank text is treated as absent in the manifest, so `''` and a missing text hash and write alike (a blank cell).

**The workbook**

- `XlsformWriter` uses PhpSpreadsheet's Xlsx writer directly. Every cell is written as an explicit string (`0`, `007` and a value that starts with `=` survive), no formula is evaluated. Text columns are `field::Name (tag)` for every language of the form, and a missing text is a blank cell, never another language's.
- The settings row always carries the form's own `central_form_id`, its title, the build's version and `allow_choice_duplicates = yes`. `default_language` is written only for a language of the form and `instance_name` only when every question it names is in the form; otherwise the validator's warning (`default_language_unavailable`, `instance_name_dropped`) is in the manifest's `warnings` and `FormBuilder` logs it.
- A list is written once however many modules use it, in the form's order with the owner's choices last and hidden choices left out. A list only a `select_one_from_file` question reads is not in the `choices` sheet.

**Attachments**

- A build carries the files its own rows refer to and no other: `AttachmentCollector::collect()` returns them sorted by name, with the problems that stop one. A `file` attachment is read from the digests `SetAttachmentFile` stored on its media row (`sha256`, `md5`, `bytes`), never from the disk; one with no file, or no digests, is `attachment_missing`. An `entity_list` attachment is `attachment_source_unavailable` until C8 binds a real `Forms\Build\EntityListAttachments`.
- A `choice_list` attachment is a CSV written by `ChoiceListCsvWriter` (UTF-8, no byte-order mark, `\n` line ends, a field quoted only when it must be) from the table `Contracts\ChoiceListCsvProvider::csvFor()` returns, or from `DefaultChoiceListCsv` when the host returns null. A table that cannot be written (no `name` heading, a blank or repeated heading, a row of another width, a cell that is not text) is `choice_list_csv_invalid`. The host returns a table, never bytes: the package is the only writer.
- `BuildFiles::store($build, $inputs)` stores the workbook and each file as the build's own private media, once, after the snapshot's transaction has committed. It writes the workbook from `$build->manifest`, copies each template file and checks the copy's SHA-256 against the snapshot: a file replaced in between is `BuildRefused` (`build_inputs_changed`). A build whose worker died before its files were stored is completed by the next call. `BuildFiles::find()` and `localCopy()` look a file up by the `attachment` custom property (`BuildFiles::NAME_PROPERTY`), because the media library cleans file names.
- `SetAttachmentFile` and `SetAttachmentChoiceList` are template actions (`templates.manage`, `TemplateLock::exclusive()`, `MarkFormsStale::forTemplate()` with `ATTACHMENT`). The file is stored before the transaction opens. The same file or list again writes and marks nothing.

**The owner's data structures**

- `OwnerDataStructures::ensure()` makes, inside the snapshot's transaction, what the owner's own additions need: a data table and mapping for an owner's repeat, an owner variable for an owner's question, a shared variable for a template question in a table that lacks it. It revives a retired variable of the same name and type, and never removes or retires anything. Inserts are `insertOrIgnore`, so two forms building at once converge on one shared variable; `withCommittedVariables()` then reads those ids with a locking read, because a plain read in the second transaction cannot see the first one's commit (`ConcurrentBuildTest`).

**State**

- `Forms\FormState::of()` / `forForms()` derive where a form stands from its row, the two builds it points at and its operations, in four queries for any number of forms. Nothing is stored that could disagree: "published" is "the two pointers are equal and the form is not marked". It reads only whether `progress` has a `draft_token` key, never the token. `Actions\ReadFormState` is the guarded entry (`forms.manage`, View).
- `Actions\DownloadBuildFile` (`forms.deploy`, View on the build's form) streams the stored workbook or one stored file through `DownloadFile`. It asks the gate before it looks the file up.
- `MarkFormsStale::consume()` and `restore()` are for the build alone. Reasons added: `ATTACHMENT`, `HOST_DATA` (for a host that marks forms when the data behind its CSV provider changes).

**Tests**

- `tests/Support/BuildHelpers.php` has `buildableForm()` (a form of `template-v1` with every attachment supplied and no mark), `supplyFile()`, `supplyAttachments()`, `snapshotOf()` (the snapshot inside a transaction), `buildInputsOf()`, `writtenWorkbook()` (writes a manifest and reads it back with the import's reader) and `writtenRows()`. `Tests\Support\FixedChoiceListCsv::install()` binds a host CSV provider.

## Deleting (C2c)

Section 5.9 of the design holds the guarded-model table; `tests/Unit/Deletion/DeletionGuardTest.php` has one dataset row per blocker.

- A guarded model implements `Deletion\ReportsDeletionImpact` (`deletionImpact()`, built with `Deletion\DeletionImpactBuilder`, counts only, no writes) and uses `Models\Concerns\GuardsDeletion`, whose `deleting` hook throws `Exceptions\DeletionRefused` when there is a blocker. It is a pure refusal, like the other model hooks.
- `GuardsDeletion` must be `use`d before `InteractsWithMedia`: the media library deletes the files in its own `deleting` hook, and hooks run in trait order. Alphabetical order gives this; `DeletionGuardTest` proves it with a current revision's workbook.
- The guard refuses; it does not cascade. An allowed `delete()` of a row that still has plain children is stopped by the foreign key. Rows with content are removed by an action: `Actions\DeleteTemplate` (`templates.delete`) and `Actions\DeleteForm` (`forms.delete`), each `Access::Change`, one transaction, children removed by query in dependency order, polymorphic rows (`odk_texts`, `media`, `odk_operations`) removed explicitly because no foreign key covers them, files removed after commit through `Deletion\StoredMedia`, and the final `$model->delete()` going through the guard. A new child table or morph needs a line in `Deletion\TemplateContent` or `OwnerTemplateContent` and in `DeletionScenarios::orphans()`. `DeleteTemplate` also deletes the data tables that exist only for the template (`TemplateContent::exclusiveDataTables()`: mapped by this template alone and holding no record) with their variables; a table another template maps to or that holds records stays.
- `Deletion\GuardsOwnerDeletion` is the optional trait for the host's owner model (`DeletionImpact::forOwner()`). The test `Team` doubles and the reference app's `Team` use it.

## Schema and migrations

The specification is section 2 of the [C2 implementation design](../../docs/plans/2026-12-21-part-c-c2-implementation.md#2-schema). `tests/Schema/SchemaContractTest.php` holds it as a literal array: change the document, the contract and the migration together.

- One table per file, `NNN_create_odk_<table>_table`, listed in order in `getMigrations()`. `028_add_odk_cyclic_references` adds the three pointer columns that close a cycle. Every other `down()` is `Schema::dropIfExists()` of its own table and reads no config. After adding a migration, re-publish it in `apps/reference` (its `PublishedMigrationsTest` compares the copies byte for byte).
- Owner columns come from `Database\OwnerColumns` (`sharedOrOwned()` adds nullable `owner_id`, the stored generated `owner_key` and a `RESTRICT` foreign key; `required()` adds a `NOT NULL` owner). Host table and key names come from `Database\HostTables`, in `up()` only; it throws `Exceptions\HostNotConfigured` before the table is created. Larastan reads migrations statically and does not follow these helpers, so it does not know `owner_id` or `owner_key` on the tables that use `OwnerColumns`: their models declare both with `@property` docblocks.
- MySQL accepts only `RESTRICT` on a foreign key over the base column of a stored generated column (`owner_id` beside `owner_key`, `odk_app_users.project_id` beside `shared_key`). Natural keys use `owner_key`, never a nullable column.
- Foreign keys are `RESTRICT` unless section 2.4 of the design lists them. A new cascade or `SET NULL` needs a row there and in `tests/Schema/OwnerContentProtectionTest.php`.
- The core ships no `media` migration. The package suites create the table from `tests/Database/migrations/0003_create_media_table.php`, a copy of Spatie's stub.
- Schema tests insert through `tests/Support/RawRows.php` (query builder, parents created on demand) so they prove the database, not a model. A test that issues DDL must `uses(ChangesSchema::class)`. `Schema::getTableListing()` without a schema lists every database on the server: pass `Schema::getCurrentSchemaName()`, or use `existingOdkTables()` from `tests/Pest.php`.

## Domain model

27 models, flat in `Models\`, one per table. The specification is section 3 of the [C2 implementation design](../../docs/plans/2026-12-21-part-c-c2-implementation.md#3-models).

| Group | Models |
| --- | --- |
| Questionnaire and choices | `Template`, `TemplateRevision`, `Module`, `ModuleVariant`, `SurveyRow`, `TemplateAttachment`, `ChoiceList`, `Choice`, `HiddenChoice` |
| Languages, forms and builds | `Language`, `OwnerLanguage`, `Text`, `Form`, `FormModule`, `FormBuild` |
| Access and operations | `Project`, `AppUser`, `AppUserForm`, `Operation` |
| Submissions and collected data | `Submission`, `SubmissionAttachment`, `DataTable`, `DataMapping`, `Variable`, `Record` |
| Reference data | `EntityList`, `Entity` |

Rules for every model (`tests/Unit/Models/GuardingTest.php` and its neighbours hold them):

- `$table` is explicit. `$fillable` is exactly the columns marked `Y` in section 2.7 of the design. Never `$guarded = []`, never `Model::unguard()`. A column a service owns (`N`) is assigned with `forceFill()` by that service; `owner_key` and `shared_key` are generated and never written. A new column must be added to `$fillable` or to the model's row in `GuardingTest`. `Operation` has nothing fillable.
- Casts go in `casts()`. Every `NOT NULL` JSON column has a default in `$attributes`. String columns with a fixed vocabulary are cast to an enum in `Enums\` (`Operations\` for the three operation enums).
- No `booted()` side effects, no global scopes, no ambient owner, no `SoftDeletes`. The only model hooks are pure refusals: `Models\Concerns\WriteOnceOwner` (an update that changes `owner_id` throws `Exceptions\OwnerIsImmutable`), `ImmutableAttributes` on `FormBuild` (`Exceptions\BuildIsImmutable`) and `GuardsDeletion` (see "Deleting").
- Every model implements `Models\Contracts\Owned`: `ownerId(): ?int` is the owner that governs access, the row's own `owner_id` or else its ancestor's. An empty owner on a child row means "part of the parent", not "shared". Only the top-level `Template`, `DataTable` and `EntityList` have a `visibleTo($owner)` scope; never treat `owner_id IS NULL` on a child as shared.
- `owner`, `creator` and `requester` are `belongsTo` relations to the host's configured classes, resolved through `Support\ConfiguredModels`. The host models need no package trait.
- `Submission` keeps Central's times to the millisecond (`$dateFormat`, `Casts\CentralTimestamp`, which converts to `app.timezone` on write). `AppUser::$token` is `encrypted` and hidden. Query lists of builds with `FormBuild::withoutPayload()`.
- Files: the five `HasMedia` models (`TemplateRevision`, `TemplateAttachment`, `FormBuild`, `Operation`, `SubmissionAttachment`) register every collection with `->useDisk(OdkLinkStorage::disk())`, so nothing lands on the media library's default `public` disk. Never call `getUrl()` on package media.

### Morph aliases

`Support\MorphAliases::MAP` gives each model a stable alias, its table name in the singular (`odk_survey_row`). The provider merges it with `Relation::morphMap()` in `packageBooted()` and never enforces or requires a map. Host models never enter the map: the owner as an operation subject is stored as the literal `odk_owner` by `Operations\OperationSubject::of()`, and `Operation` maps it back to the configured owner class (`OperationSubjectMorphTo` for eager loads, `morphInstanceTo()` for lazy loads). Package code never calls `associate()` or `getMorphClass()`, and `morphMany()` only to `Text` or `Operation` (`tests/Architecture/MorphUsageTest.php`). Use `MorphAliases::aliasFor()` when a type string is needed. Renaming an alias is a data migration.

### Factories

One per model in `database/factories`, bound with `#[UseFactory]` so they resolve in any host. They create their parents, keep the graph consistent (a build's revision belongs to its form's template, a record's owner is its form's owner) and default to a shared row where the table allows it. Where an owner is required they call `factory()` on the configured owner class, so that class needs `HasFactory` in tests, or pass `ownedBy($owner)`. `Project` defaults to an owned project because only one row may have no owner (`platform()`). `OperationFactory` force-fills and is for tests alone.

## Architecture

### No UI in this package
- This package is headless: no `Filament\`, `Livewire\` or view code, and Filament is not installed in its `vendor/`. `tests/ArchTest.php` and PHPStan (class-not-found) enforce it.
- The Filament UI lives in [`packages/odk-link-filament`](../odk-link-filament/CLAUDE.md). It uses its own namespace, `Stats4sd\OdkLink\Filament\`.

### What is left
- `Contracts/`: `FormOwner`, `PlatformUser`, `OdkLinkAuthorizer`, `SubmissionProcessor` (takes a `Support\SubmissionChange`), `AdministratorResolver`, `OperationNotifier`, `ChoiceListCsvProvider` (with `ChoiceListCsvRequest` and `ChoiceListCsv`).
- `Support/`: configured model and contract resolution, `MorphAliases`, `OdkLinkStorage`, notification recipients and the operation notification pipeline (produced by the failure listener).
- `Authorization/`, `Host/`, `Actions/` (`InstallLanguages`, `DownloadFile`, `DeleteTemplate`, `DeleteForm`, `InspectTemplateWorkbook` with its result `WorkbookInspection`, `CreateTemplate`, `ImportTemplate`, `SetModuleSettings`, `SetChoiceListSettings`, `DistributeTemplate` with its result `DistributionResult`, `CreateForm`, `WithdrawTemplate`, `SyncFormWithTemplate`, and the owner actions of C4), `Commands/`, `Http/Controllers/DownloadFileController`, `routes/odk-link.php`, `resources/data/languages.php`: see "Host API (C2b)".
- `Database/`: `OwnerColumns` and `HostTables`, used by the migrations.
- `Models/`, `Enums/`, `Casts/`, `Operations/`, `Deletion/`, `Events/`, `Listeners/`: see "Domain model", "Operations" and "Deleting".
- `Imports/Workbook/`, `Imports/Template/`, `Jobs/`: see "Template import (C3)".
- `Central/`, `Support/ProvisioningLock`, `Exceptions/CentralRequestFailed`, `Exceptions/ProvisioningRefused`, `Exceptions/AppUserRefused`, `Actions/EnsureProject`, `EnsureAppUser`, `CreateEnumeratorAppUser`, `SetAppUserForms`, `RevokeAppUser`, `ReadAppUserCredential`: see "Central (C5)". `Services\OdkLinkService` and its project trait are removed.
- `Forms/`: see "Owner content and form resolution (C4)".
- `Forms/Build/`, `Forms/FormState` and its enums, `Exceptions/BuildRefused`, `Exceptions/InvalidAttachmentUpload`, `Events/BuildingForm` (defined, not dispatched until C6b), `Actions/SetAttachmentFile`, `SetAttachmentChoiceList`, `ReadFormState`, `DownloadBuildFile`: see "Builds (C6)".
- `HelperService` (two pure helpers) is kept for its tests. The legacy `XlsImport`, `XlsformTemplateValidator`, `XlsformValidationHelper` and `XlsformValidationException` are removed; `Imports/Workbook` replaces them.

## Conventions

- Model tests live in `tests/Unit/Models` (`tests/Models` holds the host test doubles `Team`, `User` and `Note`). Build rows with the factories there; `tests/Support/RawRows.php` is for the schema tests only.
- A test of behaviour a later milestone restores is kept as a skipped expectation with `restoreIn('<milestone>', '<ids>', '<what>')` from `tests/Pest.php`. Pest runs `beforeEach` for skipped tests, so their setup lives in an `arrange…()` function called from the test body.
