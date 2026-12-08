# Target design for the ODK Link packages

**Status**: Not Started

A proposal for review, not an accepted plan. Nothing here is built. **Revised 2026-12-01** after part B was re-run against MySQL, a real ODK Central and a browser. The findings are in [docs/code-reviews/2026-12-01-package-review-round-2.md](../code-reviews/2026-12-01-package-review-round-2.md); the requirements it must keep are in the [requirements ledger](2026-11-27-hotfix-requirements-ledger.md); the work that builds it is planned in [2026-12-01-part-c-redesign.md](2026-12-01-part-c-redesign.md). Section 9 lists the decisions, with what is decided, what the evidence now points to, and what still blocks.

What changed in this revision, in short:

- Entity-list sync and ODK Central user accounts are in use on the real host and stay in scope (sections 2, 3, 7).
- Attachments are resolved per form at build time, not per template (section 5). The old model blocks template replacement.
- Draft creation, deploy and publish are designed to be resumed after any failure (section 5).
- Ingestion is designed around what ODK Central actually returns (section 7): the feed is newest first, a late attachment does not change `updatedAt`, deletions vanish from the feed, a location is a GeoJSON object.
- The host contract is explicit: no undeclared model attributes, no reliance on `Model::unguard()`, required seed data shipped by the core (sections 1, 3).
- New host-facing actions that the real host turned out to need (section 3).
- Security defaults: app users with form-level access, private media storage, authenticated routes (section 7).

## 1. Principles

- One row per real-world thing, with a natural key that contains no NULLs.
- No content flags (`updated_during_import`, `processing`, `draft_needs_update`, …) and no orchestration in model events. Every write goes through an action that knows its owner.
- A form selects **modules**; its content is resolved at build time from the module's base content plus the owner's variations.
- A build is an immutable record. Submissions are interpreted against the build that produced them.
- The core never reads an ambient "current owner".
- **Anything that talks to ODK Central can be run again.** Each step records how far it got, checks Central's state before creating anything, and a second run finishes the job instead of failing on what the first run left.
- **Problems are found before ODK Central is called, and reported as what they are.** A form that cannot be built (no languages, a missing label, an unlinked attachment, duplicate names) is refused locally with a list. A database error is never shown as "ODK returned…".
- **The host contract is code, not convention.** Everything the core needs from the host is a method on a contract or a config value that is validated at boot. The core's models work without the host unguarding them. The core ships the reference data it cannot run without.
- MySQL is the supported database (D8). The suite runs on MySQL in CI, with foreign keys on.
- Prefer the simplest design that removes a cause. Where a larger option exists it is named and deferred.

## 2. Schema

Convention: every owner-scoped table carries `owner_id` (nullable foreign key) and `owner_key` (unsigned integer, NOT NULL, `0` = global, otherwise equal to `owner_id`). Unique keys use `owner_key`, which removes the NULL-in-unique-index problem. What happens to an owner's rows when the owner goes is one decided rule (D23), not a per-table foreign-key action.

| Table | Key columns | Unique | Scope |
| --- | --- | --- | --- |
| `xlsform_templates` | title, owner morph, ODK draft columns, `settings` json (the imported settings sheet, including `instance_name`, `style`), `default_language_id`, operation columns (section 5) | | global |
| `template_imports` | template, media, checksum, status, errors json, counts json, timestamps, created by | | global; doubles as the template's revision history |
| `xlsform_modules` | template, owner, `key`, label, position, `customisation` (`none` / `extend` / `replace`), `is_optional`, `content_hash`, `retired_at` | `(template_id, owner_key, key)` | global; `owner_key > 0` is a module that exists only for that owner (Groundswell's "Local Context") |
| `module_variants` (was `xlsform_module_versions`) | `xlsform_module_id` NOT NULL, owner, `kind` (`base` / `extension` / `replacement`), `source` (`import` / `upload` / `host` / `clone` / `owner`), `base_content_hash` | `(xlsform_module_id, owner_key, kind)` | base is global, or the owner's for an owner-only module |
| `survey_rows` | variant, name, type, position, the XLSForm columns as text (including `required`, `trigger`, `default`, `repeat_count`), `extra` json keyed by the **original** header (`bind::…`, `body::…`, `instance::…`), choice list, attachment name, path | `(variant_id, name)` | follows the variant |
| `choice_lists` | template, owner, `list_name`, `is_localisable`, `can_hide_entries`, `extra_fields` json | `(template_id, owner_key, list_name)` | global; owner-level only for a list that exists solely in an owner's variant |
| `choice_list_entries` | list, owner, name, `filter_key` NOT NULL default `''`, position, extra json | `(choice_list_id, owner_key, name, filter_key)` | global, or added by an owner |
| `choice_entry_exclusions` | owner, entry | pair | owner |
| `translations` (was `language_strings`) | item morph (survey row or choice entry, through a morph map), `field` (label, hint, guidance hint, the three messages, image, audio, video), locale, `owner_key`, text, `source_hash` | `(item, field, locale_id, owner_key)` | global; `owner_key > 0` is that owner's override |
| `languages`, `locales` | as today, with unique keys; `locales` has an owner and operation columns | | |
| `owner_languages` (was `language_owner`) | owner, language, `active_locale_id` | `(owner_id, language_id)` | owner; several locales may exist per language, one is active |
| `template_attachments` (was `required_media`) | template, name, `source` (`file` / `dataset` / `choice_list` / `entity_list`), source id, the uploaded file | `(template_id, name)` | global. Which attachments a **form** needs is computed from its resolved rows at build time. |
| `xlsforms` | template, owner, title, ODK ids, `draft_build_id`, `published_build_id`, `stale_since`, `stale_reason`, `last_polled_at`, `last_poll_error`, operation columns | `(template_id, owner_id)` unless D3 says otherwise | owner |
| `form_modules` (was `selected_xlsform_module_versions`) | form, module, `included`, position | pair | owner |
| `form_builds` (was `xlsform_versions`) | form, number, `input_hash`, template import, `manifest` json (modules, variants, attachments), `schema` json, `mapping` json (repeat path → dataset), ODK version string, `step` (built, uploaded, attachments done, published), error, requested by; the xlsx as media | `(xlsform_id, number)`; `(xlsform_id, odk_version)` | owner; immutable once built |
| `submissions` | form, **`form_build_id`** (nullable until matched), `odk_id`, current instance id, `odk_form_version`, `review_state`, `submitted_at`, `central_updated_at`, `central_deleted_at`, submitter, device, `attachments_expected`, `projected_revision`, `host_processed_revision`, content | `(xlsform_id, odk_id)` including trashed | owner |
| `submission_attachments` | submission, name, `fetched_at`, the file as media on a private disk | `(submission_id, name)` | owner |
| `app_users` | project, display name, `scope` (`owner` / `enumerator`), token (encrypted, hidden), `revoked_at` | | owner |
| `app_user_forms` | app user, form | pair | owner |
| `datasets`, `dataset_variables`, `entities`, `entity_values` | as today plus: `datasets.primary_key`; `dataset_variables.position`, unique `(dataset_id, name)`; `entity_values.dataset_variable_id` as a real foreign key; `entities.owner_key`, `submission_id`, `submission_revision`, `source_path` | | owner, or global for shared lookup records |
| `managed_entity_lists` | owner, dataset, Central list name, properties synced, `last_synced_at`, error | `(owner_id, name)` | owner. Only if D13 keeps platform-managed lists. |

Dropped: `language_string_types` (an enum), `xlsform_module_version_locale`, `locale_owner`, `choice_list_owner`, every `updated_during_import`, every `processing`, `has_latest_template`, `has_latest_media`, `draft_needs_update`, `live_needs_update`, `locales.processing_count`, `templates_entity_lists` (derived at build), and every column in group B of the review's F9 table together with the code that reads it.

Delivered as one fresh migration set (the client database is rebuilt, D9 permitting). Every `down()` is tested by a rollback on MySQL.

How the main concerns map:

| Concern | In this schema |
| --- | --- |
| The same list used in several modules | One `choice_lists` row. Survey rows in any variant point at it. |
| Entries a team adds | Rows in that one list with the team's `owner_key`, ordered after global entries. |
| Entries a team removes from its context | `choice_entry_exclusions`. Survives re-import because global entry ids are stable. Applied by the build (today it is not applied at all). |
| A team extends a module | An `extension` variant: its rows are appended after the base rows. |
| A team replaces a module (including host-built "Local locations") | A `replacement` variant: used instead of the base. |
| A team rewords a question | A `translations` row with the team's `owner_key` against the base row. No clone. |
| A team adds its own questions | An owner-only module with a `base` variant the team edits row by row. |
| Rows with no module in the workbook | A module keyed from its position between named modules (`after:<previous key>`, or `start`), never from a row count. |
| A template re-import | Base variant content is updated in place with stable ids. Extensions and text overrides follow automatically. A replacement stays as it is and records the base hash it was made from. |
| A lookup CSV | A `template_attachments` row. A form that does not contain the question does not get the attachment. An attachment with no source is a build error that names it. |
| "Which version did this submission come from" | `submissions.form_build_id`, matched on `odk_form_version`; projection reads that build's `schema` and `mapping`. A submission whose version matches no build is stored and flagged, and matched later. |

### The two largest choices

**Choice lists**

| Option | For | Against |
| --- | --- | --- |
| A. One list per template, owner rows by `owner_key` (**recommended**) | Removes all six name-matching code paths and the app's sibling service. Sweep scope is one template. Export needs no grouping. A 600-choice template stores 600 entries, not 2,880. | Two modules in one template cannot hold different lists with the same name. XLSForm forbids that anyway. |
| B. Keep a list per variant, add a link to a canonical one | Smaller change | Keeps N copies and a sync step: today's defect with a pointer added. |
| C. A platform-wide list library shared across templates | "Countries" maintained once | One template's import sweeps entries another uses; needs versioning to be safe. |

**Module variation**

| Option | For | Against |
| --- | --- | --- |
| A. Extension and replacement variants, one of each per owner per module, text overrides, and owner-only modules (**recommended**; matches what Groundswell's teams actually do) | Small. Extensions and overrides follow re-imports with no merge logic. A replacement is an explicit, visible fork. | A team that wants to hide one base question must replace the whole module and then maintain it. |
| B. Row-level overlay (hide, add, reorder, edit against base rows) | Everything follows upstream | Resolution and conflict rules are a project in themselves, and hard to explain to users. |
| C. Full clone per team (today's `cloneForOwner`) | Simplest to write | Emptied by every re-import today; if protected, never follows the template. |

## 3. What a host calls

Invokable action classes in the core. Every owner-scoped action takes the owner, or a model that has one. Actions marked **new** were added in this revision because the real host needs them and had no equivalent.

| Action | Purpose |
| --- | --- |
| `InspectTemplateWorkbook(file)` | Pure check, no ODK call. Returns structured problems. |
| `ImportTemplate(template, file, by)` | Claims the template, queues one import job. Returns a `TemplateImport` whose state the UI can poll. The same action serves first upload and replace. |
| `DistributeTemplate(template)` / `WithdrawTemplate(template)` | Explicit replacements for the "available" checkbox and its `saved` hook. Which owners receive a template is `FormOwner::receivesTemplate(template)`, a method. |
| `CreateForm(template, owner)` | Creates the form and seeds its modules. Does not deploy. |
| `SyncFormWithTemplate(form)` | Adds new modules (included unless optional), in template order after their predecessor. Never changes an existing selection. Run by the import for every form, and by the build before it resolves. |
| `SetFormModules(form, selection)` | Include, exclude and order modules. |
| `UpsertOwnerVariant(module, owner, kind, definition)` | For host-built modules. Replaces all rows of that one variant. Refuses an empty replacement. |
| `ImportOwnerVariantWorkbook(module, owner, kind, file)` | The same parser, scoped to one variant. |
| `CreateOwnerModule(template, owner, key, label)`; `AddOwnerRow`, `UpdateOwnerRow`, `DeleteOwnerRow`, `AddOwnerList`, `DeleteOwnerList` | **New.** Team-only modules edited row by row. Row names are checked against the whole resolved form. |
| `CloneBaseAsReplacement(module, owner)` | Idempotent. |
| `AddOwnerChoice`, `UpdateOwnerChoice`, `DeleteOwnerChoice`, `SetChoiceExclusion` | Name validity and uniqueness live here, not in the UI. Each marks only that owner's forms stale. |
| `SetTextOverride(item, field, locale, owner, text)` | A team's wording for a question or choice. A save with no change does nothing. |
| `SetOwnerLanguages(owner, languages)`, `SetOwnerLocale(owner, language, locale)`, `CreateLocale(language, owner)`, `DuplicateLocale(locale, owner)` | **New.** |
| `ExportTranslations(template, locale, owner, withExisting)` / `InspectTranslationUpload(file)` / `ImportTranslations(…)` | Translation round trip in the core. Rows are identified by natural key (module key, row name, field; list name, entry name, filter, field), never by database id. |
| `ResolveFormDefinition(form)` | Pure read. The single place that applies variants, exclusions, label rules and attachments. Used by build, preview and validation. Exposes lookups by module key and by row name. |
| `ValidateFormDefinition(form)` | **New.** The list of reasons a form cannot be built: no languages, missing labels, duplicate names across modules, a select with no list, an attachment with no source. |
| `MarkFormsStale(form or owner, reason)` | **New.** For host data that feeds form content (locations, farms). |
| `DeployDraft(form, by)`, `PublishForm(form, by)`, `DeployOwnerDrafts(owner, by)` | Throw `FormBusy`, `FormInvalid` or `OwnerInactive`. Fire `BuildingForm` first, so a host can refresh its own variants. |
| `DownloadBuildFile(build)` | **New.** |
| `FormState::of(form)` | Lifecycle state, current operation and when it started, when the deployed draft was built, whether draft and live are stale and why, last error. No I/O. |
| `EnsureOdkProject(owner)` | Idempotent provisioning, with a repair path. |
| `EnsureAppUser(owner, scope)`, `CreateEnumeratorAppUser(owner, name, forms)`, `RevokeAppUser(appUser)` | **New.** Form-level access only (D21). |
| `PollForm(form)` and the ingestion stages (section 7); `ReconcileFormBuilds(form)` | The second is **new**: match local builds to the versions ODK Central holds. |
| `SyncManagedEntityList(owner, dataset)` | **New**, if D13 keeps platform-managed lists. |
| `…::deletionImpact()` on template, module, variant, dataset, form, owner | Counts of forms, submissions and variants affected, for confirmations and refusals. |

Events, dispatched after commit: `TemplateImportCompleted`, `TemplateImportFailed`, `OwnerVariantChanged`, `TranslationsImported`, `BuildingForm`, `FormDraftDeployed`, `FormPublished`, `FormOperationFailed`, `SubmissionIngested`, `SubmissionRevised`, `SubmissionRemoved`. Each has one broadcast name, documented.

Authorisation: one `OdkLinkAuthorizer` contract with named abilities (`templates.manage`, `templates.publish`, `choiceLists.manage`, `ownerEntries.manage`, `forms.deploy`, `forms.publish`, `translations.manage`, `submissions.view`, `submissions.edit`). The UI checks it on every action, custom ones included. Package routes check it too.

Host extension points: `UpsertOwnerVariant`; the `BuildingForm` and `TemplateImportCompleted` events; a `ChoiceListCsvProvider` contract; the existing `SubmissionProcessor`, with stated guarantees (after attachments and projection, once per revision, told whether the submission is new, revised or removed). The `location` and `conversion_rate` special cases move to the host.

Failure notifications: one per cause per form, not one per attempt per recipient. The recipient is the user who started the operation, or the configured administrators when there is none.

Shipped by the core: a command that installs languages; default locales created on demand; a boot-time check of the host contract with a clear message.

## 4. Template import

One job, five stages:

1. **Claim** the template. A second upload while one runs is refused with a message. Each import keeps its own stored file.
2. **Parse** the workbook once, with original headers, into an in-memory structure.
3. **Validate** and collect every error before writing anything: unknown languages, duplicate question names, unbalanced groups and repeats, selects referring to a missing list, duplicate choices, lists no question uses (a warning), `or_other`. Errors are stored on the `template_imports` row. This runs on every entry point.
4. **Apply** in one transaction: upsert modules by key, base variants, canonical lists, global entries, survey rows by `(variant, name)`, default-language translations, settings, attachments.
5. **Sweep** in the same transaction, by key set, not by flag: delete what belongs to **this template's base variants and global rows** and was not in the file. Owner rows are never in a sweep predicate. Modules absent from the file are retired, and deleted only when nothing references them. An attachment no row refers to is removed. Then sync and mark the template's forms stale, release the claim and dispatch `TemplateImportCompleted`.

Importing the same file twice changes nothing and keeps every id. A crash rolls back, and the claim expires. Two workers cannot interleave because there is one job. Target cost for a 400-question, four-language template: seconds, and a number of queries that does not grow with rows × languages (today: 55 s and 47,519 queries).

Checking the workbook on ODK Central (pyxform) remains useful, but as a step of the import job that reports into the same error list, not a call made inside the upload request.

## 5. Build, deploy, publish, locking

- **Lifecycle** is derived from `draft_build_id`, `published_build_id` and ODK's state: not deployed, draft, live, closed. `stale_since` records that inputs changed after the last build.
- **Claim**: `UPDATE … SET operation = ?, operation_token = ?, operation_started_at = now() WHERE id = ? AND (operation IS NULL OR operation_started_at < ?)`. One affected row means claimed. Visible to the UI, expires on a timeout, needs no cache driver. The same three columns serve forms (deploy, publish), templates (import) and locales (translation import). Edits made while a claim is held do not extend it and leave the form stale.
- **One job per operation**, not a chain. Deploy: sync with the template, fire `BuildingForm`, resolve, **validate** (refuse with the list), write the xlsx, compute `input_hash`; if unchanged and Central has that draft, stop; otherwise upload, attach, read the schema, record the build, clear `stale_since`, release.
- **Every step can be repeated.** Before creating a form the job asks Central whether it exists, and uploads a draft if so. Attachments are uploaded one by one and recorded. The build row's `step` says where a retry resumes. No database transaction spans an HTTP call.
- **Attachments are the form's, not the template's.** Only attachments its resolved rows refer to are sent. Dataset CSVs are generated for the form's owner and contain that owner's records and shared ones only.
- **Publish**: make sure the draft build is current, publish on Central with an explicit version, mark the build published, re-create the Central draft from the same file. Publishing when the live build already equals the draft build does nothing and says so.
- "Live needs update" is computed (`published build hash ≠ draft build hash`), never toggled.
- Errors keep their type. A rejected workbook shows Central's message, read into plain language where possible (the choice-label case in the ledger, L36). Anything else is reported as a platform error with a reference, not as an ODK message.

## 6. Labels and owner context

For an item, a field, a form's owner and an output locale:

1. The owner's override in that locale.
2. The global text in that locale.
3. If the locale is not its language's default: steps 1 and 2 for the default locale of the same language.
4. Otherwise empty. For a label this is a validation error that lists the items, shown before anything is sent to ODK Central (D10). Central itself accepts blank labels, so nothing else would stop them.

Never another language (ledger L40). A translation is out of date when its `source_hash` differs from the current default-language text: per string, with no import-time bookkeeping, and for every template whenever the locale was created.

Owner context:

- No global scopes in the core. The Filament package scopes its own queries.
- Jobs carry the owner id.
- `FormOwner` gains `isActiveOwner()` (default: not trashed) and `receivesTemplate()`. Reads load trashed owners, so nothing null-derefs. Actions that change or deploy throw `OwnerInactive`; scheduled work skips inactive owners.
- Removing an owner is an action with a decided effect on Central (D23), not a database cascade.

## 7. After publish

### ODK Central client

One `request()` that sets the token, timeouts, retries once on 401.2 after forgetting the token, retries GETs on 429, 5xx and connection errors with backoff, never auto-retries POSTs, and throws one exception type carrying Central's code. Token cache key includes the endpoint and account. An empty `ODK_URL` makes scheduled work a no-op with one log line.

Recommended order: add the single `request()` to the existing service first, as a bug fix. Split the trait-built service into plain classes (`Projects`, `Forms`, `FormMedia`, `Submissions`, `Datasets`, `Users`) when ingestion is rebuilt.

### Access to ODK Central

- App users get the `app-user` role on each published form, never a project role. This is the fix for review finding P1 and it goes first, on its own (plan item C0), with existing project-manager assignments removed and tokens replaced.
- Both modes of D21: one shared app user per owner, or one per enumerator with a chosen set of forms and revocation.
- Tokens are encrypted at rest and hidden from serialisation.
- Attachments and workbooks are stored on a private disk and served through authorised routes.

### Ingestion

Per-form, unique, staged jobs with tries, backoff and timeouts. Each stage records what it has done, so each can be re-run. The design follows what Central returns (review, part 2, "What ODK Central v2026.3.1 really does").

| Stage | Key and state | Notes |
| --- | --- | --- |
| Discover (`PollForm`, unique per form) | `last_polled_at`, `last_poll_error` | Reads ids and system fields only (`$select=__id,__system`), paged, plus the deleted set. Compares with an id-only local query. Finds: new ids; a changed current instance, edit count or review state; fewer attachments stored than Central has; ids Central has deleted. Order of the feed does not matter. No content loaded. |
| Store | Unique `(form, odk_id)` including trashed | Fetches one submission with `$expand=*`. Location answers are kept as returned. Sets `form_build_id` by version string; an unknown version is recorded on the row and reported once per form; it never stops the batch. |
| Attachments | `submission_attachments` | Lists the submission's attachments, fetches those Central has and the platform lacks, into a per-submission private path. Runs again while fewer are stored than expected. |
| Project | `projected_revision` | In one transaction: delete the submission's entities, rebuild from stored content using the build's schema and mapping. Location answers are stored as latitude, longitude, altitude and accuracy. A submission whose build is unknown or unmapped is left unprojected and flagged. The `Submission::updating` hook goes. |
| Host | `host_processed_revision` | After attachments and projection, once per revision. Tells the processor whether this is new, revised or removed. |

- Deleted on Central: the platform copy and its entities are deleted (D12). Rejected on Central: marked rejected and left out of projection and export by default (D12).
- At D24's scale (1,000–2,000 submissions per project) fetching one submission at a time is affordable: 0.02 s each on a local Central. A catch-up of 2,000 is a few minutes of small jobs, not one job on the worker's timeout.
- Archiving a form triggers one last poll.
- The package registers the poll in the scheduler, behind a config switch.
- Smaller alternative: patch the current loop (delete entities first inside a transaction, drop the hook, try/catch per entry, a unique lock). It removes the duplication and the blocked feed. It cannot handle late attachments, deletions, review state or the full re-download. Fallback only.

### Datasets, lookups and entity lists

- Lookup CSVs are filtered to the form's owner plus shared records, and joins use the variable's id.
- Platform-managed entity lists stay (D13): ensure the list and its properties on Central, push and bulk-push entities, adopt entities that Central created from submissions, under a per-owner lock, idempotently. `OdkDatasetService` is the transport.
- A form that reads an entity list that is not on Central fails validation, or the list is created first. On every new draft the attachment is linked explicitly, because Central does not re-link.
- Whether the admin Dataset screens stay, and who creates lookup records, is D31. As shipped they cannot be used.

### Submission editing

The current route does not work on ODK Central's defaults (review P31). Options for D20:

| Option | For | Against |
| --- | --- | --- |
| A. Keep Enketo: the core switches Web Forms off on each form it creates, prepares the edit, and sends the user there with a return URL to an authenticated, signed route | Smallest change; the return works (Enketo honours `return_url`) | Depends on a setting ODK is moving away from. The user still needs a Central login, so per-user Central accounts stay (review P36). |
| B. Send the user to Central's own edit page (Web Forms) | No dependency on Enketo | No way back to the platform; still needs a Central login. The platform learns of the edit on the next poll. |
| C. Edit inside the platform (ODK Web Forms embedded, or a platform form), submitting the edit to Central through the platform's account | No Central accounts for users; the platform controls authorisation and return | Most work. ODK Web Forms' support for embedding and editing would need its own check. |

Recommended: A now, because it restores a feature that is wanted and broken, with the poll made able to see edits whichever route made them, so B or C can replace it later without touching ingestion. Per-user Central accounts then stay, and need their own tidy-up (no plaintext password in a queued job; a real check of the browser's Central session is not possible, so the UI should say "you will be asked to log in to ODK Central").

### The rest

- Provisioning: out of the owner `created` hook into `EnsureOdkProject`.
- Export: built from each submission's own build, one sheet per dataset with a key to its parent, submission id, dates, submitter and review state, a heading row always. Per-choice columns for `select_multiple` are kept (D25): the host's export and data dictionary rely on them.
- Commands: an explicit list. Delete `odk:trs`, `odk:test-csv-media-generation`, `odk:get-submissions-quietly`; move `app:generate-submissions` to dev tooling; nothing under `app:`.

## 8. UI delivery

Proposed, replacing the current step 7 shape. This reverses a recorded decision and is decision D1. Round 2 found nothing against it: the one real host still changes no admin screen, and the click-through confirmed the admin UI's defects, which would each have to be merged by hand into every host after a publish.

- **Admin UI stays runtime library code.** `OdkLinkAdmin` gains the options a host has actually needed: template owner resolver, navigation group, `only` / `except`, a resource replacement map, and the authoriser. Fixes arrive by `composer update`.
- **Opt-in thin stubs**: a publish command that writes a class extending the package class (about ten lines), for a host that does need to change a resource.
- **Team-facing UI ships as runtime components and actions**, not pages: owner choice entries table, owner locales table with translation download and upload, draft-forms panel with a deploy action, module picker, module text editor, owner question editor, owner-forms relation manager, forms table with publish and pull, submissions tables. The host composes them into its own pages.
- Each component takes the owner explicitly, and has an "other tenant gets 403/404" test in the reference app.
- The admin UI is rewritten where it is shaped by the old model: one replace action, import progress and failure shown on the template, a choice list resource on canonical lists, variants shown by kind inside the template, read-only dataset relation tabs, impact confirmations on every delete.

Step 7 would become three parts: **7a** admin runtime clean-up (plugin options, authoriser, translation layer, single replace action, import status); **7b** team components for choice entries, draft testing, translations and owner forms; **7c** module editing, picker, submissions and the post-publish screens, after the corresponding core work.

## 9. Decisions

Status: **Decided** = taken with Dave on the date shown. **Evidence** = not formally decided, but round 2 found what the real host does; the plan assumes this unless told otherwise. **Open** = needed before the plan item shown can be detailed.

### Blocking the schema or the shape of step 7

| ID | Decision | Status and recommendation | Blocks |
| --- | --- | --- | --- |
| D1 | Admin UI delivery: host-owned stubs with the plugin deleted (as recorded), or plugin with options plus opt-in thin stubs? | **Open.** Recommend plugin with options. | Step 7 |
| D2 | Are team-facing components in scope for step 7? | **Open.** Recommend yes, as 7b and 7c. | Step 7 |
| D3 | Is a team's variation of a module per team (shared by that team's forms from the template) or per form? May a team have two forms from one template? | **Open.** Recommend per team, one form per template per team. | C1 |
| D4 | Do teams change a module's structure, or only its wording? | **Evidence:** wording only inside template modules; whole questions only inside a team-only module. The schema above assumes this. | C1 |
| D5 | When the base module changes under a team's replacement: flag only, block publishing until acknowledged, or offer "discard my replacement"? | **Open.** Recommend flag, with a discard action. | C6 |
| D6 | Should a choice list with the same name in two templates be the same list? | **Open.** Recommend independent for now. | C1 |
| D7 | May a team edit or relabel a global choice, or only add its own and hide global ones? What happens when a team-added choice later appears in the template? | **Open.** Recommend add, hide and relabel (as a text override); report the clash, do not merge silently. | C1 |
| D8 | Is SQLite a supported production database? | **Decided 2026-12-01:** MySQL only. | — |
| D9 | Do any other hosts need to upgrade a live database in place? | **Open.** If none, one fresh migration set. | C1 |

### Form-definition behaviour

| ID | Decision | Status and recommendation | Blocks |
| --- | --- | --- | --- |
| D10 | A label is missing in a team locale and in the default locale of that language: build with a blank, or refuse to build? | **Open.** Recommend refuse, listing the items. Central accepts blanks, so refusing is the only protection. | C3 |
| D11 | A template contains a language the platform does not know: reject, or create the language? | **Open.** Recommend reject with a clear message. A known language with no default locale gets one created. | C2 |
| D14 | After a template re-import: rebuild team drafts automatically, or mark them stale until someone deploys? Are live forms ever republished automatically? | **Open.** Recommend mark stale; never republish live forms automatically. | C2, C3 |
| D15 | Optional modules: off by default for existing forms when a new one appears? Can a team exclude a non-optional module? | **Open.** Recommend off by default; no. | C2 |
| D16 | May a module be both extendable and replaceable for the same team? | **Open.** Recommend no: one `customisation` value per module. | C1 |
| D17 | Is "one Platform row owns all shared templates" permanent? | **Open.** | C1 |
| D18 | Is distributing a template to all owners reversible? What happens to team forms on withdraw, and on template delete? | **Open.** Recommend withdraw stops new forms; delete is refused while forms have submissions. | C7 |
| D19 | One translation locale per language per team, or several with a choice per form? | **Evidence:** several may exist, one active per language per team. | C4 |
| D32 | Rows with no module in the workbook: allow (keyed by position) or reject? | **Open, new.** Recommend allow. | C2 |

### After publish

| ID | Decision | Status and recommendation | Blocks |
| --- | --- | --- | --- |
| D12 | A submission deleted or rejected on Central. | **Decided 2026-12-01:** rejected → soft-deleted or marked rejected; deleted → deleted. | — |
| D13 | Entity lists: is Central the source of truth, or the platform? | **Evidence:** both directions are in production use. Keep the transport and add a managed sync to the core. Confirm the core should own it, not the host. | C10 |
| D20 | Who edits submissions, and by what route? | **Decided 2026-12-01:** editing is wanted. **Open:** the route (section 7, options A–C). Recommend A now. | C12 |
| D21 | App users. | **Decided 2026-12-01:** both modes. | — |
| D22 | When a question is renamed or removed in a new version, do old answers keep the old variable name? Is re-projecting history required? | **Evidence:** the host already suffers from the current behaviour. Recommend keep under the build's names; re-projection as an explicit action. | C9, C11 |
| D23 | Archiving or deleting an owner: close its Central forms and project? What happens to its submissions? | **Open.** No behaviour exists today on either host. | C6, C8 |
| D24 | Scale. | **Decided 2026-12-01:** 1,000–2,000 submissions per project over 1–5 forms; test at 2,000, stress at 5,000. | — |
| D25 | Per-choice boolean values for `select_multiple`. | **Evidence:** the host's export and data dictionary rely on them. Keep them in projection and export. | C9, C11 |
| D33 | Existing app-user tokens on Groundswell staging have project-manager rights. Rotate them (new QR codes for every team) when the fix lands, or only remove the role? | **Open, new.** Recommend rotate: a token that has been in a QR code cannot be assumed private. | C0 |
| D34 | Where do submission attachments live in production (local private disk, S3)? | **Open, new.** Private in any case. | C0, C9 |
| D35 | Should the package register its own poll schedule? How often? | **Open, new.** Recommend yes, every 15 minutes, switchable in config. Groundswell has no schedule at all today. | C9 |

### UI and operations

| ID | Decision | Status and recommendation | Blocks |
| --- | --- | --- | --- |
| D26 | Who uses the admin panel: Stats4SD staff only, or client admins? | **Open.** Sets how much guarding and translation the admin side needs. | 7a |
| D27 | Authorisation: default-deny abilities the host must grant, or permissive with optional policies? | **Open.** Recommend default-deny. | C7 |
| D28 | Should a platform admin see and edit a team's private choices and variants from the admin panel? | **Open.** Recommend visible, labelled with the owner, read-only by default. | 7a |
| D29 | Translation mechanism for the package UI: Laravel key files or gettext? | **Open.** Recommend key files in the package. | 7a |
| D30 | Is broadcasting a supported host requirement? | **Open.** Recommend polling must always work; broadcasting optional. | 7a |
| D31 | Is the admin Dataset UI staying? Who creates lookup records, and can a record be shared by all teams? | **Open, more urgent:** as shipped a dataset lookup cannot be set up through the UI at all. | C10 |

## 10. From design to work

The work items, their order, the ledger rows each owns and how each is verified are in [2026-12-01-part-c-redesign.md](2026-12-01-part-c-redesign.md).
