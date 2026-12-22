# Target design for the ODK Link packages

**Status**: Not Started

Revised 2026-12-21. The [interactive design](../ODK%20Link%20Target%20Design.html#decisions) records the decisions made on 2 December. This specification incorporates them and the subsequent review. It replaces the 1 December proposal. [Part C](2026-12-01-part-c-redesign.md) gives the implementation order, the [ledger](2026-11-27-hotfix-requirements-ledger.md) gives acceptance criteria and the [measured review](../code-reviews/2026-12-01-package-review-round-2.md) explains the failure cases.

Use this document for implementation. Section 9 records the 21 December decisions and accepted defaults. These take precedence over the open questions in the HTML. The refinements here concern historical exports, build identity, concurrent operations, retries and closing collection before the final pull. The HTML remains the decision record, including its original workflow diagrams.

## 1. Boundaries

- **Core** owns the schema, form rules, actions, jobs, storage and Central client. A call names its owner or supplies a model that determines the owner. No ambient tenant, global owner scope, model-event orchestration or writes on page load.
- **Host** supplies its owner and user models, permissions, the word for an owner and application-specific behaviour. No Platform model, country contract or region tables. A template can be shared or private to one owner.
- **Filament** provides the runtime admin plugin and components for the host's own team pages. Both call the same actions as a headless host.
- **Central** serves the forms to phones and receives submissions. Only the platform publishes forms. Staff with their own Central login may correct submissions there. The platform learns of changes on the next pull.
- **Collected data** consists of data tables, variables and records. **Reference data** consists of entity lists and entities that forms read or update. These have separate lifecycles.

## 2. Schema

One fresh set of core migrations for MySQL with foreign keys enabled. Hosts rebuild the database. No legacy schema, compatibility migration or old-line port. The reference app republishes the package migrations in dependency order. Create cyclic references such as current revision and draft build pointers after their targets exist, and remove them first on rollback.

The 27 domain tables below use the `odk_` prefix. Model names omit it, for example `Template`, `Module`, `Form`, `FormBuild` and `Record`. Tables supplied by the host and media library are separate. Keys below are unique unless described as references. Ordinary primary keys and timestamps are omitted.

Where rows may be shared, `owner_id` is a nullable foreign key and `owner_key` is generated as `COALESCE(owner_id, 0)`. Reserve zero for shared rows. Use `owner_key` in natural keys. Owner-only rows require an owner. A child inherits its parent's visibility restrictions, so template content with no owner inside a private template stays private. Use stable morph aliases for text items, operation subjects and package media. Never promote private rows to shared by nulling an owner on deletion.

### Questionnaire and choices

| Table | Key | Content |
| --- | --- | --- |
| `odk_templates` | Stable id | Owner, title, settings JSON, default language, current successful revision, withdrawal date, Central test form id independent of title |
| `odk_template_revisions` | template, number | One uploaded workbook, checksum, creator and import timestamp, empty on failure. The operation records the outcome |
| `odk_modules` | template, owner_key, key | Workbook module key, label, position, optional, replaceable, retired date. An owner can also create a private module |
| `odk_module_variants` | module, owner_key | Template content, one team's replacement or the sole variant of a team module. Content hash, base hash and, for owner content, `managed_by` of `host` or `team` |
| `odk_survey_rows` | variant, name | Type, position, path, choice list, attachment name, XLSForm columns as text and extra JSON keyed by original header |
| `odk_template_attachments` | template, name | Source of `file`, `choice_list` or `entity_list`, source reference or uploaded file |
| `odk_choice_lists` | template, owner_key, list_name | One template list across modules, or a list for owner questions. Admin settings `owners_may_add` and `owners_may_hide`, extra fields |
| `odk_choices` | list, owner_key, name, filter_key | Template or owner choice, position and extra fields. Empty filter is the empty string |
| `odk_hidden_choices` | owner, choice | A team excludes a template choice from its form, files and translations |

### Languages, forms and builds

| Table | Key | Content |
| --- | --- | --- |
| `odk_languages` | tag | Installed reference languages with names. Regional tags such as `fr-SN` are distinct languages |
| `odk_owner_languages` | owner, language | Position in the team's ordered selection |
| `odk_texts` | item type and id, field, language, owner_key | Survey row or choice, label, hint, guidance, message or media field, text and source hash for overrides |
| `odk_forms` | template, owner (D3) | Title, stable Central form id, draft and published build references, `stale_since`, reason, last poll and closure times |
| `odk_form_modules` | form, module | Included and position, including owner-only modules |
| `odk_form_builds` | form, number and separately form, central_version | Template revision, requester, immutable workbook, `input_hash`, manifest including resolved choices and attachments, Central schema, frozen mapping and Central progress step |

### Access and operations

| Table | Key | Content |
| --- | --- | --- |
| `odk_projects` | owner_key | Central project id, name and archive time. Shared row for template checks (A5) |
| `odk_app_users` | Stable id | Project, display name, owner or enumerator scope, encrypted hidden token and revocation time |
| `odk_app_user_forms` | app user, form | Named forms the credential may access |
| `odk_operations` | subject type and id, active lock | One run with type, status, step, counts, errors, optional input file, requester, start and finish times. Release the lock by setting it to NULL on completion so history can accumulate |

### Submissions and collected data

| Table | Key | Content |
| --- | --- | --- |
| `odk_submissions` | form, central_id | Stable Central id, current instance id, Central version, nullable build until matched, review state, submitter, device, submitted and Central update times, attachment count, `records_revision`, `host_revision` and content JSON |
| `odk_submission_attachments` | submission, name | Fetch time and private media |
| `odk_data_tables` | owner_key, name | Name, label and optional identifying variable. Shared template structure or owner additions |
| `odk_data_mappings` | template, owner_key, path | Target data table for the root (empty path) or repeat. A team may have a mapping for its own repeat |
| `odk_variables` | data table, owner_key, name | Label, type, position and current choice list where applicable. Owner variables can extend a shared table |
| `odk_records` | submission, source_path | Owner, data table, parent record, submission revision and answers in `values` JSON. Path identifies an instance, including nested repeats |

### Reference data

| Table | Key | Content |
| --- | --- | --- |
| `odk_entity_lists` | owner_key, name | Property definitions and delivery via `csv` or `central` |
| `odk_entities` | entity list, UUID | Owner, label, properties, platform or submission origin, originating submission when available, Central version and last push time |

Keep adopted entities independently of their source submission. On deletion remove the provenance link if needed. Retain historical variables while records use them. Removing a current choice list must leave the frozen definitions readable.

## 3. Host API and operations

Action names are proposed. Mutations check the actor, ability and owner before accepting work. Jobs carry explicit subject and owner identity and recheck availability. Scheduled work has an explicit system context. The UI checks the same abilities for visibility and every custom action. Routes enforce access independently.

- Validate owner and user contracts and configuration at boot. `FormOwner` supplies `isActiveOwner()` and `receivesTemplate(template)`. Core models guard their own attributes. Install languages by command. Report each missing precondition by name.
- `OdkLinkAuthorizer` covers `templates.manage`, `templates.delete`, `templates.publish`, `choiceLists.manage`, `ownerChoices.manage`, `forms.manage`, `forms.delete`, `forms.deploy`, `forms.publish`, `appUsers.manage`, `owners.archive`, `texts.manage`, `entityLists.manage` and `submissions.view`. Deny access unless the host grants it (D27). Check the specific subject on retries, downloads and destructive actions.
- Keep `ChoiceListCsvProvider`, `SubmissionProcessor` and the pre-build host hook. Host-specific location and conversion rules stay in the host. Workbooks, imports and submission media use a configurable private disk and authorised downloads.

### One operation per run

Insert the operation and acquire its lock atomically before dispatch. Dispatch after commit. The unique active lock excludes a second start, including while queued. Track template import on a template, deploy and publish on the same form build lock, translation import and pull on separate form locks, entity sync on its list, and archive on its owner. A pull may use many small jobs under a single operation. Coordinate them through completion.

Each step records progress. Use the operation id to check that a worker still owns the active run before writing results, issuing further remote changes or releasing the lock. After timeout, close the abandoned run as failed before claiming a new one. A superseded worker cannot finish its successor or overwrite newer state. Reconcile remote outcomes after an interrupted call. Never hold a database transaction open across HTTP. Failure, dispatch errors and retries must leave a recoverable state and a terminal outcome.

Emit outcome events after commit. `BuildingForm` runs synchronously before resolution so the host can refresh its inputs. Notify once per cause, with the initiating user or configured administrators as appropriate. Import failures go to administrators. Pull failures identify the form and owner. Keep details on the authorised operation, redact secrets and show a safe, short message to the user. Use `OperationFailed` and the specific outcome events below without duplicate notifications.

## 4. Template import and distribution

1. `InspectTemplateWorkbook(file)` gives immediate local feedback, including missing module keys and unknown languages. `ImportTemplate(template, file, by)` serves first upload and both replace entry points. Keep each workbook as a revision and queue one job under the template lock.
2. Parse once in the job, preserving original headers, expressions, zero values and settings. Validate duplicate question names, unbalanced groups and repeats, missing lists, duplicate choices, unsupported `or_other` and language headers. Report all issues together. Every survey row must name its module. Give unnamed closing rows stable internal identities from their openers and omit them from translation.
3. Warn about unused lists. Run Central's workbook check against an isolated test copy in the platform project, separate from team drafts and the last good revision. Keep local and Central errors distinct. Linking a future team attachment is a build precondition.
4. In one transaction upsert template content by its keys, including text, settings and attachment definitions. Preserve module settings chosen in the UI. Create default data tables, mappings and variables for the root and repeats, preserving explicit mapping overrides. Keep existing ids on repeat import.
5. In the same transaction sweep only this template's missing base content. Retire absent modules until unreferenced. Protect owner content even through parent deletion. Retain referenced parents outside the current definition until their dependants are resolved. Report ambiguous renames and owner/template choice collisions without silently merging. Block an ambiguous build until the collision is resolved. Resolve a rename only with stable identity.
6. `SyncFormWithTemplate` adds new modules immediately after their template predecessor without moving existing selections. Skip inactive owners safely. Mark affected forms when inputs change, advance the current revision and finish. An identical upload adds history only. Failure leaves current content intact. Emit `TemplateImportCompleted` or `TemplateImportFailed`. Never deploy as a side effect.

`SetModuleSettings` controls optional and replaceable independently. Ignore `localisable_module`. `DistributeTemplate` calls `CreateForm` for eligible owners, enforcing privacy first. Creation seeds modules without deploying. `WithdrawTemplate` prevents new forms while existing forms continue. `deletionImpact()` reports dependencies before deletion. Refuse template deletion while forms exist and form deletion while it has submissions. Check local constraints before any remote deletion.

## 5. Resolve, translate and validate

`ResolveFormDefinition(form)` is the single pure read for preview, validation, translation and build. `ValidateFormDefinition` returns all local problems before upload.

1. Apply `SetFormModules` selections in form order. Use a replacement where allowed, otherwise the template variant. Team-only modules sit in the same order. `ReplaceModule`, `ImportModuleReplacement`, `CopyModuleForOwner` and `DiscardReplacement` manage replacements. Refuse empty replacements. Host-managed ones are read-only on screen. Emit `ModuleReplacementChanged` after a change commits. Flag a changed base by hash (D5). `CreateOwnerModule` and row and list actions let a team maintain its own questions. Check names across the whole form.
2. Resolve each list once. Keep template order, omit hidden choices, then append team choices. `AddOwnerChoice`, `UpdateOwnerChoice`, `DeleteOwnerChoice`, `HideChoice` and `UnhideChoice` enforce permissions and name rules. Apply the same definition to CSV attachments and translation files.
3. `SetOwnerLanguages` chooses ordered languages. Use the template languages if none are chosen (A3). A language absent from the template needs team text. `SetOwnerText` takes precedence over template text in the same language. Never borrow another language. Report missing required labels by item and language, including choices, before sending the form. Optional text may be empty.
4. Resolve only referenced attachments, including owner-filtered CSVs. List missing sources. Use `instance_name` only when all referenced questions exist, otherwise log and use the default. Omit an unavailable default language with a warning.
5. `SetDataMapping(template, path, dataTable)` can direct multiple templates to an existing table. The resolver describes missing owner structures for private questions, replacements and repeats without writing. The build action creates them before taking the snapshot. Validate each path and variable against the effective form and permitted table. Never silently combine incompatible definitions.

### Two templates feeding one data table

A team can use both `main_indicators_farmers` and `main_indicators_market_sellers` by creating a separate template for each questionnaire. Map the root path (`''`) of both templates to the same `DataTable`, `main_indicators`. Each mapping is unique within its template, owner scope and path. The destination table can occur in many mappings. The same rule applies to repeat paths.

Each submission contributes one root record to that table. Every record remains traceable through its submission to the originating form and build. Shared variables must be compatible. Each template keeps its own choice lists, even when names match. Sharing a destination does not grant access to another team's records.

### Translation round trip

Translate the finished team form. `ExportTranslationFile(form, withExisting)` emits each included text once with read-only template reference text and blank or filled columns for each team language. Match module/question/field or list/choice/filter/field within that form. Ignore closing rows. Find columns by heading.

`InspectTranslationFile` reports unknown rows, missing columns and blank overwrites before confirmation. Rejecting removes only the candidate file. `ImportTranslationFile` revalidates scope and the source text at confirmation, writes team text under a form operation and emits `TranslationsImported` with a link to test. Preserve the source hash the translator saw or flag changed source for review. Stale text stays in use. For A4, hash the template text in the same language if present, otherwise the template default. This rule only affects freshness.

## 6. Central, builds and publishing

### Transport and provisioning

One request path handles timeouts, credentials cached by endpoint and account, one reauthentication on 401.2, and bounded backoff for transient GET failures. Never blindly retry a write. Surface Central's error code separately from local exceptions. Scheduled work with no endpoint logs once and exits.

`EnsureProject(owner)` and `EnsureAppUser(owner, scope)` run on demand. Serialise provisioning per owner or project, check both local and Central state and repair partial creation. Concurrent first callers must converge on one project and shared credential. `CreateEnumeratorAppUser` limits access to chosen forms. Assign the `app-user` role by system name on published forms only. A QR code permits listing, downloading and submitting those forms. `RevokeAppUser` invalidates access. No project manager grants or Central account creation for platform users.

### Build identity and history

`FormState::of(form)` reads local draft, published and closed pointers plus operations. Report current work, last failure and snapshot time. `MarkFormsStale` sets a hint for affected forms only. No-op edits and equivalent replacements leave it alone. Changes to host data or generated files must also mark affected forms.

Compute `input_hash` deterministically from ordered resolved rows and choices, languages and text, effective settings, host-generated content and the names, delivery modes and content digests of attachments. Cover the bytes of generated CSVs and uploaded files. Exclude incidental timestamps, revision and operation ids, generated version strings and workbook packaging metadata. Preserve meaningful order.

Freeze the resolved choice codes, labels, filters, exclusions and owner additions in the manifest. Retain the workbook and reproducible attachment inputs, language and module definitions, structure and mapping needed to interpret that version. Treat snapshot content as immutable. Central progress and the returned schema can be recorded as steps complete.

**Mapping changes (M1).** When the effective mapping changes, mark affected forms as possibly out of date. Compare the resolved mapping as well as the form hash for draft reuse and live differences. The next explicit publish creates a new version even when the workbook content is identical. Submissions use the mapping frozen in their own build, including late arrivals and corrections to older submissions. Saving a mapping or publishing a version never moves historical records.

A future tool could let an authorised user explicitly move selected historical submissions to a new mapping. That workflow is outside this release.

### Deploy and publish

1. `DeployDraft` acquires the form build lock. `DeployOwnerDrafts` orchestrates changed forms through the same action. Sync modules, run `BuildingForm`, resolve and validate. Capture a consistent snapshot. Clear only the hint covered by that snapshot, for example by consuming it atomically at snapshot time and restoring it on failure. Never clear a later edit at completion.
2. Reuse a matching draft only when Central still has it. Otherwise persist the pending build, workbook, intended Central identity and version **before** the first remote form write. Check actual Central state before creating or replacing a draft. Upload and record attachments individually, explicitly link synced lists, then read back the schema. Retry the same build after an interruption. Keep the original error.
3. Advance the draft pointer after successful completion and emit `FormDraftDeployed`. Show a test link and QR only for a current, unexpired draft. An edit after the snapshot leaves the form marked for another build.
4. `PublishForm` holds the same lock throughout. Refresh a changed draft first, reuse a current one and skip a repeat publish. Publish with the explicit version, record the live build, grant the correct form access and recreate the Central draft from the same files without changing the snapshot time. Resume unfinished access or draft restoration even when publication already succeeded. Emit `FormPublished` once. `DownloadBuildFile` authorises access to the exact workbook.

## 7. Reference data, submissions and export

### Entity lists

`CreateEntityList`, `UpsertEntity` and `DeleteEntity` manage platform reference data. CSV delivery includes shared and requesting-owner entities only. `SyncEntityList(list, owner)` holds a list lock. Ensure the team's Central list and properties, push platform changes and deletions, and adopt entities created by submissions once by UUID. The platform then owns them. Record Central versions. On failure leave local sync state unchanged and check remote progress on retry. Link each new draft explicitly. Delivery of shared lists is A7.

### Ingestion

`PullForm` runs manually, on a configurable schedule (D35) and at closure. Use a separate pull lock per form and small retryable jobs with timeouts. Reject stale job results for superseded revisions. Track progress through retries so an interruption after storing answers does not strand later work.

| Stage | Behaviour |
| --- | --- |
| Discover | Page through ids and system fields (`$select=__id,__system`) and the deleted set. Compare instance id, edit count, review state and attachment counts. A late file need not change `updatedAt` |
| Store | Fetch changed submissions with `$expand=*`. Match the stable submission id and the build's Central version. Store unknown versions, flag once per form and continue with others. No automatic adoption of externally published versions |
| Attachments | List and fetch missing files privately per submission. Revisit when availability changes. Refresh changed media on edits |
| Make records | In one transaction replace records for that revision using its build's schema and mapping. Keep repeat parent keys, zeros, multi-select lists and latitude, longitude, altitude and accuracy. Flag unprojectable versions. Keep rejected submissions without records and exclude them from normal exports |
| Host | After required files and records are ready, pass a stable submission identity, revision and new, revised or removed outcome to `SubmissionProcessor`. Record success only after the callback succeeds |

Deletion on Central removes the local submission, files and records. Preserve enough identity for a retryable removal notification without depending on the deleted row. Emit `SubmissionIngested`, `SubmissionRevised` or `SubmissionRemoved` after commit. A completed revision is skipped. A crash between an external host effect and the success write can repeat delivery, so host processors deduplicate by identity, revision and outcome. Database-only work can share a transaction.

### Export and archive

Export in chunks, one sheet per data table with headings even when empty, parent keys, submission id, dates, submitter and review state. Union variables and per-choice columns from the included builds, including removed choices. Expand multi-select lists only at export. Historical rows keep their original names. Never use the current list alone.

`ArchiveOwner` blocks new changes, **closes collection on Central first**, completes a final pull for every affected form, revokes app users and marks the owner archived. Allow this final pull even though collection is closed. Resume from recorded progress on failure. Emit `OwnerArchived`. Skip inactive owners in scheduled work, refuse mutations with `OwnerInactive` and preserve authorised reads. Refuse owner deletion while submissions exist.

## 8. UI delivery

Keep `OdkLinkAdmin` with options for navigation, resource selection and the authoriser. The host decides who may enter the panel and which actions they can take. Authorised platform admins see team-owned customisations labelled with their owner and read-only by default. Editing requires an explicit additional host grant, enforced in the core and UI. Apply ability checks to templates, revisions, module and choice settings, data mappings, entity lists, operations and deletion impact. Both replace entry points share one action. Report queued, successful and failed work distinctly. Escape user and Central text. Never display raw exceptions.

Team components take an explicit owner. Hosts compose module selection, replacements, question editing, choices, languages, translations, drafts, publishing, pulls, submissions, access and operation history into their own pages. Show only authorised actions and explain who can deploy to viewers. Test every component against another team's user. No UI copying command, generated stubs or platform submission editor.

## 9. Decision record

The [HTML decisions](../ODK%20Link%20Target%20Design.html#decisions) supersede the earlier options. Recorded choices include runtime plugin and team components (D1–2), MySQL and a fresh schema (D8–9), deletion and rejection handling (D12), platform-owned entity lists (D13), fixed or replaceable modules and shared or private templates (D16–18), languages without locales (D19), deferred platform editing (D20), both credential modes (D21), archive behaviour (D23), expansion at export (D25), mandatory module keys (D32) and staging revocation only for old credentials (D33). Plan for 1,000–2,000 submissions per project and stress at 5,000 (D24). Test corrections made directly on Central, but never publish forms there outside the platform.

### Confirmed on 2026-12-21

| IDs | Decision |
| --- | --- |
| D3 | One form per owner per template. Create a separate template for a second form, even if the questionnaires are nearly identical. Both can [populate the same data table](#two-templates-feeding-one-data-table). |
| D6 | Choice lists belong to one template. Matching names across templates never imply shared identity. |
| D26 | Any user authorised by the host may use the admin panel. Current hosts usually restrict it to Stats4SD staff and sometimes include client admins. The package imposes neither restriction. |
| D27–28 | Deny by default. Authorised platform admins can view team-owned customisations read-only. Hosts can explicitly grant additional permissions, including editing. |
| M1 | Version mapping changes on the next explicit publish. Preserve each submission's original mapping. Any historical move would require a separate manual action. |

### Accepted implementation defaults

Use these defaults, including A1–A11, without further confirmation. Reassess only if implementation uncovers a reason to change them. D21 was already decided even though shown in the HTML's open list.

| When | IDs | Default |
| --- | --- | --- |
| C2 infrastructure | A5, A6, D34 | Shared project with empty owner for template checks. Separate pull lock from the common deploy/publish lock. Use a configurable private disk. Choose production local storage or S3 before deployment |
| C3 import | A1–2, D11, D14–15 | New modules fixed and mandatory. Refuse making one fixed while replacements exist. Admin controls choice permissions. Reject unknown languages. Mark changes only. New optional modules start excluded, mandatory ones cannot be omitted |
| C3–C4 structure | A8–9, D22 | Create template structures at import and owner additions at build. Retain variables with historical values and preserve build-era names |
| C4 adaptation | D5, D7 | Flag changed replacement bases and offer discard. Permit owner additions, hiding and rewording. Report name collisions without merging |
| C4 languages | A3–4, D10 | Fall back to template languages when none selected. Compare team text against template text in that language, otherwise the template default. Refuse missing required labels |
| C8 lists | A7, D31 | Shared lists via CSV. Sync only owner lists to Central. Admin manages shared lists, team or host manages its own |
| C9 operations | A10–11, D35 | No reopening workflow or platform editing permissions and accounts in this release. Schedule pulls every 15 minutes by default, switchable |
| UI | D29–30 | Laravel language keys. Polling always works, broadcasting optional |

D4's observed host needs are covered by team text, replacements and team-only modules. The old extension and locale decisions no longer apply. See [Part C](2026-12-01-part-c-redesign.md) for delivery and checks.
