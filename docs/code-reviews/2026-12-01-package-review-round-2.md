# Review of `odk-link-core` and `odk-link-filament`, round 2 (measured)

**Date**: 2026-12-01
**Branch**: `package-review-and-redesign` at `ca48b50` (package source identical to `dev` at `91d6c3f`)
**Reviewer**: Claude (automated multi-angle review: six parallel evidence streams, synthesised)
**Scope**: all of `packages/odk-link-core` and `packages/odk-link-filament`, `apps/reference` as their host, a real ODK Central v2026.3.1, MySQL 8.4, and the Groundswell app (`/data/sites/groundswell_platform` at `7f4a2bd`, package submodule at `dbc5add`) as evidence of real use. No package source was changed.

Part B, round 2, of [docs/plans/2026-11-27-package-review-and-redesign.md](../plans/2026-11-27-package-review-and-redesign.md). This document **supersedes** [2026-11-27-package-structure-review.md](2026-11-27-package-structure-review.md), which was written without a database server, a real ODK Central or a browser. Finding ids from that review (F, P, U) are kept; new findings continue the numbering. The plan that follows from these findings is [docs/plans/2026-12-01-part-c-redesign.md](../plans/2026-12-01-part-c-redesign.md). The requirements the redesign must keep are in [docs/plans/2026-11-27-hotfix-requirements-ledger.md](../plans/2026-11-27-hotfix-requirements-ledger.md).

## How to read this

- **Method.** Round 1 read the code and predicted. Round 2 ran it: the reference app on MySQL with queue workers, real template uploads through the admin UI and through the same code paths from the command line, real deploys and publishes to ODK Central, submissions posted to Central's REST API (including edits, deletions, rejections, late attachments and 5,000-submission loads), a browser driven through the admin UI as four different users, both package suites on fresh `vendor/` folders and on MySQL, and a read of the Groundswell app's local checkout.
- **Verdicts.** *Confirmed* = reproduced as predicted. *Changed* = real, but differs from the prediction in the way stated. *Refuted* = does not happen. *Not tested* = see the last section. Nothing is marked confirmed that was not observed.
- **Ids.** `F` = form-definition half of the core, `P` = post-publish half and ODK transport, `U` = Filament UI and reference app. `L` = ledger row. `D` = a decision in the Part C plan.
- **Severity** is judged for a non-expert user going slightly off the main path.
- **Paths.** `C/` = `packages/odk-link-core/`, `M/` = `C/src/Models/OdkLink/`, `I/` = `C/src/Imports/XlsformTemplate/`, `J/` = `C/src/Jobs/`, `E/` = `C/src/Exports/`, `S/` = `C/src/Services/OdkLinkServices/`, `mig/` = `C/database/migrations/`, `F/` = `packages/odk-link-filament/`, `R/` = `F/src/OdkAdmin/Resources/`, `GS:` = the Groundswell app.
- **Synthetic data only.** Every form, workbook and submission quoted here was made up for the run. The anonymised client data on Central was read to learn response shapes and sizes; none of it is reproduced.

## Summary

1. **Act now, before any redesign: the enumerator QR code is a project-manager credential (P1, confirmed).** With only the token from the QR code, a request to ODK Central can read and export every submission in the team's project, list every other app-user token, change or delete forms, and delete the whole project. This was measured on the same Central version Groundswell staging runs; one probe project was deleted this way. A form-level `app-user` assignment is enough for ODK Collect and gets 403 on all of that.
2. **Submission photos are public (P30, new).** Attachments and every workbook are stored on the `public` disk. `GET /storage/<n>/photo.jpg` returns the photo with no login, and `<n>` is a sequential integer.
3. **A guest can rewrite a household's data (P2, confirmed).** An unauthenticated GET on the submission update route calls Central with platform credentials and re-projects the submission. One request took a submission from 10 entities to 3.
4. **A fresh install cannot reach a published form without a developer.** In the reference app it took five scratch schema changes, a seed for languages and string types, an undeclared column on the host's `Team` model, hand-written dataset records and one manual deletion on Central. Each obstacle fails late and with a misleading message (part 0).
5. **The three critical form-definition defects are confirmed on MySQL** (F1, F2, F3). Re-uploading the *same* template file gave new ids to 20 of 20 unfiltered choices, deleted every team's hidden-choice setting and team translations of those choices, and emptied a team's customised module for good. They are structural; the case for a redesign of that half stands.
6. **Templates that use a CSV lookup (`select_one_from_file`) cannot be maintained (F26, new, critical).** "Replace XLSForm" fails if the lookup is not linked, fails if it is linked to a dataset, fails if the new file removes the question, and a team form that lacks the question cannot deploy.
7. **With two queue workers the first import of a template fails almost every time** (F15: 5 of 5 runs with two workers, 4 of 5 with three), after the UI has said "saved successfully".
8. **What is published is often not what the screen says.** An edited label is not flagged, so Publish sends the old text (F7). The first deploy after a template change leaves out new modules while the flags say current (F27). A hidden choice is never left out of the form (F19). "Live needs update" depends on whether the form has been deployed an odd or even number of times (F10).
9. **Ingestion duplicates and loses data in ordinary use** (P8, P9, P11, P12, P13, P14, P15 all confirmed): an edit or any retry doubles the household, 20 submissions polled twice gave 21 households, every location answer is dropped, a late photo is never fetched, deletions and rejections on Central are never seen, and a submission made on the previous form version loses renamed and removed questions. The export then carries all of it (76 rows for 71 submissions) and its repeat sheets cannot be joined to their parent (P32).
10. **Submission editing does not work on a current ODK Central** (P31, new). New forms have Web Forms switched on, which bypasses the Enketo flow the core depends on. The user sees "Record not present".
11. **Scale (decision D24): fine for a trickle, fragile for a catch-up.** A first pull of 2,000 small submissions took 53 s against a 60 s worker timeout; 3,000 more timed out; at 5,000 every poll downloads 9 MB and the worker exits on its memory limit; the export needs 746 MB (P25).
12. **Round 1 was wrong about what is dead code.** Groundswell runs a 1,186-line farm-entity sync on `OdkDatasetService` and gives every platform user an ODK Central account through `OdkUserService`. Both stay. Groundswell also never schedules polling: submissions arrive only when a user presses a button, synchronously in the web request.
13. **The admin UI findings are confirmed by clicking through it** (part 3): 25 of round 1's 26 confirmed, some with changes, and 8 new. A user with no role deleted a template. Two replaces of the same template in a row corrupt it, with one worker and nothing on screen (U4). A template title can carry script that runs for the next admin (U22). The stubs question is unchanged: the one real host modified no admin screen.
14. **The tests could not have caught any of this.** Core coverage is 36%, the Filament package 9%. The SQLite suite runs with foreign keys off; six passing tests assert a known defect as the expected result; no test deploys, publishes, re-imports or runs two workers.

## Part 0. From a fresh install to a published form

This is the path a new host takes. Each row is something the run hit, in order. "By hand" means a developer with database or tinker access; an admin using the UI could not do it.

| # | Step | What happened | What was needed |
| --- | --- | --- | --- |
| 1 | `migrate:fresh --seed` on MySQL 8.4 | Passes. Round 1 predicted three failing migrations: refuted (see F39). | — |
| 2 | Seeder creates a `Platform` and a `Team` | Each synchronously creates an ODK Central project and an app user with the manager role (P1, P22). The platform's project is named `Laravel- Laravel Platform.php1`. | — |
| 3 | Upload a template | No language is recognised: the core seeds no languages and no language string types (F23). `Language::create()` throws `MassAssignmentException` (F29). | By hand: seed 12 string types, languages and default locales with models unguarded |
| 4 | Upload a workbook Central rejects | HTTP 500 on the request; the page shows nothing (U1). | — |
| 5 | Upload a valid workbook | "XLSForm Template Updated … saved successfully" while the import is only queued (U13). One worker: import completes in about 1 s. | A queue worker; exactly one (F15) |
| 6 | "Make Template Available" | Nothing happens. The hook filters owners on `should_receive_all_xlsform_templates`, which exists only as a docblock on the `FormOwner` contract (F31). | By hand: add the column to the host's `teams` table |
| 7 | Forms are created and deploy | Central rejects them: "The survey element named 'consent' has no label or hint". A team with no languages gets a form with no label columns (F31). 6 notifications for one cause. | By hand: attach languages and locales to each team |
| 8 | Deploy again | The draft is created on Central, then the CSV lookup step aborts ("dataset … is not set"). The retry gets HTTP 409 from Central, which is all the user is told. Every later deploy also 409s (F30). | By hand: delete the orphan form on Central |
| 9 | Give the lookup a dataset | `datasets.primary_key` does not exist; the admin form cannot add a variable (`type` has no default); there is no way to add records; a record shared by all teams cannot exist (P33). | Scratch migration; records written in tinker |
| 10 | Deploy | Without `xlsform_versions.is_draft` (F9): Central has the draft, the form row says deployed, there is no version row, a "published" event fires on the retry, and the admin is told "the ODK Server returned … SQLSTATE[42S22] Unknown column 'is_draft'". | Scratch migration |
| 11 | Link sections to datasets (needed before any submission can be processed) | Saving the template edit page fails: `dataset_variables.order` does not exist. With the column, every save doubles the variable rows (no unique key for the upsert). | Two scratch migrations |
| 12 | Publish, submit, poll | Works. Nothing schedules the poll (P21). Without step 11 every submission fails processing with "Attempt to read property id on null" (P9). | A scheduler entry the package does not document |

Groundswell works because its own migrations, seeders, `Model::unguard()` and team setup code supply all of this.

## Part 1. Core, form-definition half

Templates, modules, module versions, survey rows, choice lists, language strings, locales, build, deploy and publish.

### The six root causes

All six are confirmed by execution.

| # | Cause | Measured |
| --- | --- | --- |
| 1 | No canonical choice list | `ref-survey-v1.xlsx` has 6 lists; the import stores 8 (`yn` and `crop_list` once per module). A 40-list, 600-choice template stores 192 list copies and 2,880 entries. Labels reach the first copy only; a copy that holds a team string never regains its default labels (F4). |
| 2 | Template-wide relations include team versions | A team's clone of a module lost all 10 rows on the next re-import, including the team's own question (F2). Groundswell's host-built "Local …" versions now carry `xlsform_module_id`, so they are in scope too. |
| 3 | Identity by name or nullable key | 20 of 20 entries with a NULL filter get a new id on every import; 4 of 4 with a filter keep theirs (F1). One "Local household" version was shared by two templates' forms (F5). |
| 4 | Side effects in model events that writes bypass | Of 16 kinds of change tested, 5 set `draft_needs_update` (F7). A template re-import sets it only by accident, through one `UPDATE` per survey row. |
| 5 | `processing` as a lock | A double dispatch lost the form's file; the early release allowed two uploads; two back-to-back replaces left a corrupt template (F8). |
| 6 | No locale-inheritance rule, no missing-owner rule, ambient owner | A team locale with 6 strings gave a form with every other French label blank (F12). Team A's translation file contained team B's private choice (F13). |

### Findings

Evidence in the last column is from the run on MySQL unless it names a file.

| ID | Sev | Finding | Verdict | Evidence and what a user sees |
| --- | --- | --- | --- | --- |
| F1 | Critical | Global choice entries are re-created with new ids on every template import (`I/XlsformTemplateChoicesImport.php:66`; unique key with a NULL column, `mig/007:31`). | Confirmed | Same file imported twice: 20 new ids, 40 strings deleted and re-created. With team data present: both "removed from context" rows gone, team-locale strings on unfiltered choices deleted, team-locale strings on filtered choices and on survey rows kept. An admin re-uploads to fix a typo and every team's hidden choices come back. |
| F2 | Critical | Template re-import deletes team content in any owner variant that keeps `xlsform_module_id`. | Confirmed | Clone made with `cloneForOwner`: 10 rows before, 0 after; never refilled, including after a later import. The team form then builds without that module, and its deploy fails with an unrelated message (F26c). |
| F3 | Critical | The import deletes every empty choice list in the database (`I/XlsformTemplateWorkbookImport.php:65`). | Confirmed, both parts | Another template's empty list and a host-built local list were deleted silently. Where a `required_media` row points at the list, the import fails on the foreign key *after* re-creating entries and deleting their strings: every unfiltered choice in the template is left with no label in any language, and `processing` is reset so the UI offers a new upload. On Groundswell's schema that foreign key is `SET NULL`, so there it is always silent. |
| F4 | High | One list per module version; labels go to the first copy, `AddMissingChoiceListStrings` skips any copy that has a string. | Confirmed (was inferred) | In a team clone, filtered entries kept their team string and lost English and French for good; the generated form has a choice with no English label. |
| F5 | High | Variant and module identity is a display name. | Confirmed | Second `cloneForOwner` for one team: unique-index error. One "Local household" row (module id NULL) used by forms of two templates. Setting a module to `replace` switched forms to an *empty* local version: one form had no questions at all (L25). Modules dropped from a workbook stay, empty and attached. Rename: confirmed, but it shows one import later than predicted. See also F28. |
| F6 | High | `syncWithTemplate()` re-adds deselected modules. | Confirmed | Team removes `livelihoods`; the first save after any template import puts it back. New module `assets` (between `household` and `crops` in the workbook) is attached only on an unrelated save, with the same `order` as `crops`, and is generated after it (L14, L15). |
| F7 | High | `draft_needs_update` is unreliable and Publish trusts it. | Confirmed, one change | Not set by: editing a label (model or query), hiding a choice, selecting, removing or re-ordering modules, uploading media, changing the team's locale, deleting a team entry. Set by: a template re-import (every form, changed or not), a `SurveyRow` or global `ChoiceListEntry` model save. Edited a label, pressed Publish: Central's live form has the old label and the form reads current. Round 1 said imports do not set the flag: they do, by accident. |
| F8 | High | `processing` is not a lock. | Confirmed, one change | Two requests loaded before either dispatches (a double-click): both deploy jobs fail with "There is no XLSForm file attached to this form", the form's file is gone, nothing reaches Central, and both notifications blame "the ODK Server" (predicted: two uploads). In the early-release window: two uploads, confirmed. Replace with file A then file B before the first import has finished: 46 entries instead of 26, unbalanced repeats, rows with no labels, `processing = 0`. One worker is enough (U4). `publishForm()` while busy returns null with no message or log. |
| F9 | High | Code uses columns and tables no core migration creates. | Confirmed; list corrected | Two groups (table below). Hit in the run: `xlsform_versions.is_draft`, `datasets.primary_key`, `dataset_variables.order` and its unique key. See part 0 rows 9–11. |
| F10 | High | `live_needs_update` is toggled, and events are derived from the toggle. | Confirmed, stronger | It flips on every deploy *attempt*, retries included. `XlsformWasPublished` fired on every second draft deploy of a form that was never published. After a publish the form always reads "live needs update". `XlsformDraftWasDeployed` fires only on alternate deploys (L34). |
| F11 | High | The workbook round trip is lossy and partly silent. | Confirmed, three corrections | Lost between upload and the form on Central: a `required` expression (stored as 0; the bind is absent), `default` 0, `repeat_count` 0 (the repeat becomes unbounded and its count field disappears), `trigger`, `guidance_hint`, `bind::…`, `body::…` and `instance::…` columns, settings `default_language`, `instance_name` (always the literal `"instance"`), `style`, the workbook's `form_id`. Changed: choice order (alphabetical), a choice name with a space (`north east` → `north_east`, so stored answers differ). Corrections: `parameters` is exported; `bind::`-style columns are not stripped but kept under a slugged header pyxform ignores; a language with no default locale does not drop silently, it fails the import (F29). An unseeded language through the list-page Replace is silent, as predicted. |
| F12 | High | No label fallback; staleness is one flag per (version, locale). | Confirmed, one change | Blank cells, no fallback to the default locale of the same language. Central **accepts** the form (the core sends `ignoreWarnings=true`), so enumerators see empty questions; round 1 said Central rejects it. Re-importing the identical file marks every team locale "needs update". |
| F13 | High | Owner context is ambient, inconsistent and unguarded. | Confirmed | Team A's translation file contains team B's private choice. Deleting a team with a private choice fails on a foreign key; without one it cascades locally and leaves 7 forms and the project on Central, 7 media files, and its local module versions with `owner_id = NULL` (F36). Soft-deleted owner: not testable (reference `Team` has no `SoftDeletes`). |
| F14 | Medium | Orchestration in model hooks. | Confirmed | "Make available" creates and deploys a form per team inside the request (1.7 s for 3 teams with a large template). Deleting a form deletes it on Central before the local delete is known to work (P17). |
| F15 | Medium → **High** | Import chain ordering, cost and flag residue. | Confirmed, stronger | Two workers: `Attempt to read property "id" on null` at `I/XlsformTemplateSurveyImport.php:59` in 5 of 5 first imports (3 workers: 4 of 5). Result: modules and lists, 0 rows, 0 entries, `processing = 0`, after the page said saved. A failed import leaves sweep flags set, and the next import then keeps stale rows and doubles entries (58 instead of 28). Cost for 408 questions × 4 languages: first import 41 s, re-import 55 s and 47,519 queries, one form build and deploy 10 s and 11,306 queries. No timeout at that size; the two 14 s string jobs scale with columns × rows × list copies. |
| F16 | Medium | `RequiredMedia`: sweep flag never reset; insert without `type`. | Confirmed (flag) | All 15 rows had `updated_during_import = 1` after their imports, so the cleanup can never match. The removal case cannot be reached at all (F26d). |
| F17 | Medium | `FinishChoiceListEntryImport` special cases. | Confirmed | Works on MySQL through its JSON text match. Run for a module version: `Call to undefined method XlsformModuleVersion::requiredDataMedia()`. |
| F18 | Medium → Low | Entity lists deleted and re-created on every build; path from the raw title. | Mechanism confirmed; consequences not reproduced or refuted | 24 concurrent builds re-created the rows 24 times and never lost the `entities` sheet. A `/` in the title only makes a sub-directory. |
| F19 | Medium → **High** | The build ignores "removed from context". | Confirmed | A choice the team hid is in the team's form, before and after any re-import. The feature has no effect on `dev`. `json_keys` is acceptable now (D8: MySQL only). |
| F20 | Medium | Translation export: duplicates, unstable ids, fatal on an empty template. | Confirmed | Each choice once per module copy; hidden choices listed; row identity is the database id that F1 changes; `Call to a member function values() on null` for a template with no modules. A question with no hint in the template cannot be given one through the file. |
| F21 | Medium | `XlsformTemplate::deployDraft()` calls a method templates lack. | Confirmed | Uploads the draft, then `Call to undefined method XlsformTemplate::xlsformVersions()`; its opening `save()` marks every form not current. |
| F22 | Medium | Accessors with I/O. | Confirmed in real use | Groundswell's forms table shows `live_submissions_count` per row: one Central call per row per render. At 5,001 submissions the accessor downloads the whole metadata list to count it. With a dead session it silently returns null. |
| F23 | Medium | Missing uniques; nothing seeded. | Confirmed; one part refuted | Duplicate rows accepted in the removal, completion and language pivots (a team had English twice). "The toggle then needs two clicks" is refuted: one detach removes both. Nothing seeded: part 0 row 3. |
| F24 | Low | Dead and broken code. | Confirmed, list corrected | `Submission::parent()` always throws `ArgumentCountError`. Eight relations query columns or tables that do not exist (F9, group B). `OdkDatasetService`, `OdkUserService` and `HasOdkCentralAccount` are **not** dead (part 5). |
| F25 | Medium → **High** | Test gaps. | Confirmed, measured | Part 4, "Suites". |
| F26 | **Critical** | **A template with a CSV lookup cannot be replaced or deployed in four situations.** (a) Lookup not linked: `testOnOdkCentral()` aborts with "The dataset for the required media item … is not set", after the new draft is already on Central. (b) Lookup linked to a dataset: `TypeError: Cannot assign null to … DatasetAsMediaAttachmentExport::$locales`, because the template's owner is the Platform, which has no locales. (c) A team form that does not contain the question (module deselected, replaced or emptied): deploy fails with "The file … is not an expected file name for this ODK form template" after the draft was replaced on Central. (d) A new file that removes the question: fails with (c)'s message if a file is attached and (a)'s if not; the stale `required_media` row can only be removed in the database. | New | Each reproduced. Only a hand-attached static CSV lets a replace through, and then (d) still blocks. The admin sees "XLSForm Template Not Saved … ODK Returned the following error: …" for errors ODK did not return. |
| F27 | High | **The first deploy after a template import builds from the old module set.** `deployDraft()` queues the export first; `syncWithTemplate()` runs later, inside the deploy job's `save()`. | New | After v2: the first draft had no `assets` questions and no end note, Central accepted it, `draft_needs_update = 0`, `has_latest_template = 1`. A team that deploys once and publishes goes live without the new module; measured on Central for one form. A second deploy is right. |
| F28 | High | **The name of an unnamed block of rows embeds a row counter** (`"<title> - Unspecified Module <n>"`, `I/XlsformModuleImport.php:45-55`). | New | The same trailing note was module `…24` in v1 and `…22` in v2. Each change in the count creates another module, moves the row (new id, strings re-created) and leaves the old module empty and attached to every form. One template ended with four generic modules for one row. |
| F29 | High | **The core only works if the host calls `Model::unguard()`.** `Language`, `Locale` and `TemplateEntityList` have neither `$fillable` nor `$guarded = []`. | New | Uploading a template with an `entities` sheet: HTTP 500, and a half-created template (row saved, Central form created, 5 modules, 0 rows, nothing queued). Importing a workbook with a language that has no default locale: fails at `LinkModuleVersionToLocales` after rows are written, leaving a template with no labels in any language. Groundswell unguards globally with the comment "so that the package XlsformTemplate model can be created". |
| F30 | High | **Draft creation cannot be resumed.** The form is POSTed to Central before media and before any local write. If anything after that fails, `odk_id` is never stored, and every later attempt POSTs again and gets 409. | New | Part 0 row 8. The first exception is released for retry without being logged; the user's notification shows only the 409. No repair path in the app. |
| F31 | High | **Host preconditions are undeclared and fail silently.** `should_receive_all_xlsform_templates` (docblock only); owner languages (a form with no label columns is built and sent); seeds. | New | Part 0 rows 3, 6, 7. |
| F32 | Medium | `localisable_module` set to `extend` in a later upload never reaches forms that already have the module; `replace` swaps them on the next save. | New | Forms created before and after the change differ. |
| F33 | Medium | A team locale created before a template is uploaded is never linked to that template's versions. | New | 0 pivot rows; "needs updating" never shows for newer templates. |
| F34 | Medium | A second upload deletes the first upload's stored file while its chain still runs (single-file media collection). | New | `ImportAllLanguageStrings: FileNotFoundException`; part of the corruption in F8. |
| F35 | Medium | A team's new choice entry marks every team's forms as needing a draft; deleting it marks nobody's. | New | Other teams see "needs update" for no reason. |
| F36 | Medium | Deleting a team removes its forms by database cascade, so the delete hook never runs. | New | 7 forms keep accepting submissions on Central; orphan project row and media; ownerless local versions that now look global. Groundswell soft-deletes teams and also leaves Central untouched (D23). |
| F37 | Low | Lists in the choices sheet that no select uses are dropped without notice. Two more sweep flags are never reset. | New | 20 of 40 lists in the large workbook were not imported. |
| F38 | Medium | Publishing with no changes creates a new version on Central each time. With no draft on Central it creates duplicate local version rows instead (P18). | New | Devices re-download the form after every press of Publish. |
| F39 | Medium | Migrations are not what they say. `018`: `->constrained()` on a string column creates no foreign key. `016`: `nulllable()` is ignored, so `type` is NOT NULL (this breaks the admin variable repeater). `000` throws unless the owner model is configured and its table exists. `down()` drops the wrong table in `003`, `008`, `027`, `031`, and `023` drops one of three, so `migrate:rollback` fails on MySQL. | Replaces the round-1 claim that `016`, `018`, `027` fail on MySQL (refuted) | `SHOW CREATE TABLE` after a clean migrate; rollback error at `026`. |

### F9: the schema gap, corrected

Round 1 listed these together. They are two different problems.

| Group | Columns and keys | What to do |
| --- | --- | --- |
| A. Exists in Groundswell's own migrations, missing from the core, and needed | `xlsform_versions.is_draft`; `dataset_variables.order` and unique `(dataset_id, name)`; `datasets.primary_key`. From the hotfix line: `xlsform_templates.instance_name`, `default_language`; `xlsforms.draft_snapshot_at`, `draft_claimed_at`. Host model: `<owners>.should_receive_all_xlsform_templates`. | Part of the core's schema (plan item C1) |
| B. Used by core code, in **no** schema anywhere | `xlsforms.has_locales`, table `locale_xlsform`, `choice_list_entries.model_type/model_id`, `xlsform_modules.updated_during_import`, `xlsform_template_sections.data_subject_dataset_id`, `dataset_parents.foreign_key_variable_id`, `entities.uuid`, `datasets.choice_list_id`, `entity_values.odk_project_id`, `entity_values.dataset_variable_id`, `xlsform_module_version_locale.language_id` and `.xlsform_module_id`, `submissions.xlsform_id`, `countries.owner_id`, table `country_language`, `xlsforms.odk_project_id`, `xlsform_module_versions.country_id` | Delete the code. It cannot run on any host. |

Differences between the two schemas that change behaviour: `required_media.choice_list_id` (core restrict, Groundswell set null); `selected_xlsform_module_versions.xlsform_module_version_id` (core cascade, Groundswell no foreign key, so its repair command deletes orphans by hand); `xlsforms.xlsform_template_id` (core cascade: deleting a template removes every team's form row; Groundswell restrict); `datasets.name` (Groundswell unique globally, so the app names per-team datasets `<name>_<team id>`).

### Keep, rewrite, delete

Unchanged from round 1 except:

| Item | Round 1 | Now |
| --- | --- | --- |
| `OdkDatasetService`, `OdkDataset` | Dead; delete or wire | Keep. It is the transport for a real host feature. Add a managed entity-list sync on top (part 5). |
| `OdkUserService`, `HasOdkCentralAccount` | Dead | Keep until the editing route is decided (D20); then keep or delete as a whole. |
| `RequiredMedia` | Fix the sweep | Redesign: attachments belong to what a *form* contains, resolved at build time (F26). |
| Generic module naming | Not noted | A stable key for unnamed rows (F28). |
| Model guarding | Not noted | Every core model declares its own fillable or uses explicit attribute assignment; no reliance on host unguard (F29). |

## Part 2. Core, post-publish half and ODK transport

Three things to know first, updated:

- **In this monorepo the half still has no consumer.** In Groundswell it has several: a manual "get submissions" button, a submissions resource, its own export from `entities`, Enketo editing, the entity service and Central user accounts.
- **It cannot run on a fresh install** (part 0 rows 9–12).
- **Ingestion needs rebuilding as staged, idempotent steps.** Round 1 said so from reading; the run shows the failure in every ordinary situation tried.

### What ODK Central v2026.3.1 really does

Measured facts the design has to respect. Raw responses are recorded outside the repository.

| Topic | Fact |
| --- | --- |
| App-user roles | A project-level `manager` assignment gives the key token 41 verbs, including reading submissions, listing app users with their tokens, and deleting the project. The `app-user` role has two: read open forms, create submissions. A form-level `app-user` assignment is enough for Collect (form list, download, submit). Revoking an app user makes its token 403 at once. Role ids differ per install; use the system name. |
| Submission list | `GET …/submissions` has no paging, no attachment counts and no form version. `updatedAt` is null until a submission is first edited or reviewed. Deleted rows are absent unless `?deleted=true`. |
| OData | `$top`, `$skip`, `@odata.nextLink`, `$count`, `$select` and `$filter` on `__system` fields work. `$select=__id,__system` is about 340 bytes per row against 12.6 KB with `$expand=*` on a real 453-field form. The feed is **newest first**. |
| Geopoint | A GeoJSON object by default: `{"type":"Point","coordinates":[lon,lat,alt],"properties":{"accuracy":n}}`. With `$wkt=true`: `"POINT (lon lat alt)"`, accuracy lost. |
| Repeats | Nested arrays only with `$expand=*`; each instance has its own `__id`; a repeat with no instances has no key. |
| Edits | The submission keeps its original `__id`; `meta/instanceID` changes; `__system.edits` goes up; `reviewState` becomes `edited`. |
| Deletes | Soft delete. The row vanishes from list, feed and count; visible with `$filter=__system/deletedAt ne null`. Restorable. |
| Review state | `PATCH` sets `updatedAt`. Rejected rows stay in the feed with `reviewState: rejected`. |
| Late attachment | Raises `attachmentsPresent`. Does **not** change `updatedAt` and writes no audit entry. Only the counts in `__system`, or re-listing attachments, reveal it. A missing attachment returns 404 with the same body as an unknown name. |
| Versions | `formVersion` is the version at first creation. A submission for the previous version is still accepted after a new one is published. Draft submissions are gone after publish. |
| Drafts | A draft with the published version string is accepted; the publish then fails with 409.6 unless `?version=` is given. Without `ignoreWarnings=true`, warnings are a 400.16. |
| Missing labels | A label blank in one language: accepted, no warning. A choice blank in every language: warning only. A question blank in every language: 400.15. The "itemset" error that `ChoiceLabelDiagnostics` reads (L36) needs every entry of a list blank in all languages **and** a `choice_filter` on the question. |
| Entity lists | A form that reads a missing list publishes with the attachment missing. Central links a list automatically only if it exists when the form's first draft is created; later drafts inherit the unlinked state and need `PATCH …/draft/attachments/<name> {"dataset": true}`. |
| Sessions | 24 hours. A deleted session, no token and a bad token all return 401.2, so 401.2 is a safe signal to log in again once. |
| Editing | New forms have `webformsEnabled: true`. `GET …/submissions/<id>/edit` then redirects to Central's own Web Forms page: no Enketo record is prepared and there is no return URL. With it off, Central prepares Enketo and redirects there; a caller-supplied return URL is ignored by Central; Enketo's own page honours a `return_url` query parameter with no host check. A prepared Enketo record is readable without a cookie while cached. Either way the browser needs a Central web-user login. |

### Findings: security and cross-owner leakage

| ID | Sev | Finding | Verdict | Evidence |
| --- | --- | --- | --- | --- |
| P1 | **Critical** | The app user is given the project `manager` role (`S/OdkProjectService.php:61`) and its token is in the QR code. | Confirmed | See "What Central really does" and summary item 1. Also measured on a project the reference app itself created. The staging line has the same call (`OdkProjectService.php:64` in the Groundswell submodule), so its projects are assigned the same way; this was read, not run against staging. Groundswell puts the QR in `Team::$appends`, so every serialised `Team` carries the token. |
| P2 | High | The submission update route has no middleware. | Confirmed, with more effects | Never-edited submission: HTTP 500, `updated_at` set to NULL, `updated_by` set to the platform account. Edited submission: 302 to `/` and the submission re-projected with the current template (10 entities → 3). Unknown id: 500. The session never starts on this route, so a signed-in user is also sent to `/`, never to the stored return URL. |
| P3 | High | Lookup CSVs contain every owner's records; two relations join on variable name only. | Confirmed | Alpha Team's Central project received Alpha Team 2's village on the first deploy; a team owning no record got both. `DatasetVariable(households, region)->values()` returned 3 rows belonging to another dataset. |
| P4 | Medium | Isolation is an ambient scope on two models. | Confirmed in use | Groundswell strips it by hand in 10 places with `withoutGlobalScopes()`, which also removes soft-delete scoping. |
| P5 | Medium | Attachments are downloaded to a shared temporary path. | Changed | Two overlapping pulls: one fails with "Disk named 'public' cannot be accessed" because the other moved the file. With identical bytes a swap could not be told apart from this. An edit adds one more copy of each attachment (3 rows after 2 edits). |
| P6 | Low | Token exposure through serialisation; cache key not keyed by server. | Confirmed (first part) | `Team->load('odkProject.appUsers')->toJson()` contains the token twice. Nothing is hidden. |
| P30 | **High** | **Attachments and workbooks are publicly readable.** The download goes to `local`, then the media library moves it to its default disk, `public`. | New | `curl http://reference.test/storage/22/photo.jpg` → 200 with no session; ids are sequential. The same for every template and team workbook. The core's storage config reads `config('filesystem.default')`, a key that does not exist (P24). Groundswell publishes no media-library config and its `.env.example` sets no `MEDIA_DISK`, so it has the same default unless the staging `.env` overrides it; that file was not available to check. |

### Findings: data integrity and idempotency

| ID | Sev | Finding | Verdict | Evidence |
| --- | --- | --- | --- | --- |
| P7 | Critical | Schema gaps in this half. | Confirmed | F9 table; part 0 rows 9–11. |
| P8 | High | Projection is not idempotent. | Confirmed in five ways | Edit on Central: 2 household trees (constant, not growing). Processor throws once, worker with retries: 2 trees, no failed job, no notification. Two overlapping polls of 20 submissions: 21 households. Worker killed during processing, retried: 2 trees. A failed projection leaves an empty root entity behind (not transactional), so the later retry also gives 2. The host processor runs once per attempt and is not told whether a submission is new or revised. |
| P9 | High | Projection uses the template's current sections, not the submission's version. | Confirmed | A submission on v1 received after v2 was published lost a renamed question and both nested-repeat rows (5 entities → 3) and was given v2's choice columns. The stored `xlsform_versions.schema` holds the right structure and is never read. A root section with no dataset fails every submission at `S/OdkSubmissionService.php:323`; nothing requires the link before publishing, and the fix needs `queue:retry`. A removed repeat stays `is_current`, and old variables are never retired. Groundswell's own submission view carries a TODO about the same thing. |
| P10 | High | A `select_multiple` whose list cannot be resolved fatals. | Confirmed | Module deselected by the team (no republish is forced): `Attempt to read property "choiceListEntries" on null`, not retried, and an empty root left behind. `or_other` reaches the same line; not run through an import because only the list-page Replace accepts it. |
| P11 | High | Location answers are dropped. | Confirmed (was inferred) | `location` absent from the entity, empty in all 76 export rows; present only in `submissions.content`. |
| P12 | High | Attachments: late, missing, interrupted, and processor ordering. | (a) confirmed; (b) Central side confirmed; (c) confirmed by killing the worker; (d) only on a `sync` queue | (a) Photo uploaded after the poll: never fetched over two more polls. (c) Pull killed part-way: the submission in flight never gets its photo, because it is already "ingested". (d) On a database queue the pull job finishes its downloads before a worker can start processing; on `sync` the processor sees no media. |
| P13 | High | An unknown form version stops the pull. | Confirmed, one correction | The feed is newest first, so submissions **newer** than the bad one are ingested and everything **older** is blocked, on every poll, with two notifications each time. The error tells the admin to run a command that does not exist. Fix needed an insert into `xlsform_versions`. Groundswell has its own repair command for this, so it has happened. |
| P14 | Medium | A locally deleted submission edited on Central breaks the pull; the "quiet" pull causes double projection. | Confirmed, same correction | Duplicate-key failure on every poll until someone restores the row in tinker. Quiet pull then normal poll: 2 trees for each of 3 submissions. |
| P15 | Medium | Deletions and review states on Central are never mirrored. | Confirmed | No change locally after a reject and a delete; there is no column for review state. Decision D12 now defines the required behaviour. |
| P16 | Medium | A non-UTC app timezone destroys the projection on edit return. | Confirmed, worse | The filter window is three hours off, the result is empty, entities are deleted, then a `TypeError`. Repeating the call under UTC does not restore them, because the content is unchanged: the household is missing from exports until it is edited again. Groundswell runs UTC. |
| P17 | Medium | Deleting a form with submissions deletes it on Central first. | Confirmed | Central form and its 9 submissions gone; the local delete fails on a foreign key; the form stays active and every poll then fails with a 404 and two notifications. |
| P18 | Medium | Version rows after publish. | Confirmed | After a publish: `odk_version_id` holds the draft's version, two active version rows per form, `live_needs_update = 1`. With no draft on Central: a new local row with the same version string on each publish; later submissions attach to the oldest, inactive one (all 5,001 in the scale run). |
| P19 | Medium | Archiving stops polling at once. | Confirmed | A submission uploaded just before archiving was never ingested. |
| P31 | High | **Submission editing cannot work on Central's defaults.** `Submission::editOnEnketo()` assumes the `/edit` call prepares an Enketo record. | New | In a browser: "Loading Error … Record not present. It may have expired." Works only after `PATCH form {"webformsEnabled": false}` by hand. The return URL is not URL-encoded. The edit path, unlike the poll path, does not call the host processor and does not refresh media. A real Enketo save and its redirect were not driven (see "Not tested"). |
| P32 | High | **The export cannot be analysed.** | New | Repeat sheets have no heading row and no parent key while `datasets.primary_key` is null, which it always is without hand-editing (no column, no UI). The main sheet has no submission id, date, submitter or review state; headings come from the current template, so a renamed question's 68 earlier answers have no column; the per-choice values of `select_multiple` are stored but not exported; `instanceID` and `instanceName` appear as answers; duplicates from P8 are exported (76 rows for 71 submissions). Groundswell does not use this export; it wrote its own from `entities`. |
| P33 | High | **Dataset lookups cannot be set up or used as shipped.** | New | No UI or importer creates records. The `label` column of the generated CSV is always empty (it needs a `dataset_variables` row the admin form cannot save), so the device shows blank choices. A record shared by all owners cannot exist (`entities.owner_id` NOT NULL) and a shared dataset cannot be chosen (U11). Property columns come out in a different order per project. A new lookup record reaches devices only after a full publish. |
| P34 | Low | Sections and variables drift: `dataset_variables.order` is always 0 (`$order++` inside an arrow function); collection timestamps from the submission are not stored (Groundswell shows a `survey_started_at` column that is always empty). | New | — |

### Findings: robustness and performance

| ID | Sev | Finding | Verdict | Evidence |
| --- | --- | --- | --- | --- |
| P20 | High | No 401 recovery, timeouts or retry policy; one notification per failure per recipient. | Confirmed | Session invalidated: all pulls fail on every poll, 12 notifications after two polls (3 forms × 2 admins × 2). The only self-healing path is a draft deploy, the one call site that forgets the token. `ProcessOdkSubmission` and `PullSubmissionsFromXlsform` declare no tries: a worker killed mid-pull later fails the job with `MaxAttemptsExceededException` without running it. |
| P21 | Medium → **High** | No overlap protection; the poll is neither scheduled nor documented; no `ODK_URL` guard. | Confirmed; worse in real use | Overlap: P5, P8. `ODK_URL` empty: "Processing…" three times, exit 0, then three failed jobs and six notifications. **Groundswell does not schedule the poll at all**: the only trigger is a button that runs the pull synchronously in the web request. |
| P22 | Medium | Provisioning in the owner `created` hook. | Mechanism confirmed; failure case not tested | Creating a team makes two Central calls inside the request. Central could not be stopped to test a partial failure. |
| P23 | Medium | A form that reads a missing entity list is published without it. | Confirmed on Central; not run through the core | Publish returns 200 with the attachment missing. |
| P24 | Low | Storage config and local-path assumptions. | Confirmed | The misspelt key is why the download disk is always `local`; see P30 for the consequence. No S3 test. |
| P25 | High | Every poll downloads and loads everything. | Confirmed; numbers below | The growing cost is per **new** submission: `xlsformVersions()->with('submissions')` reloads every stored submission, with content, for each new entry (`S/OdkSubmissionService.php:165`). |
| P26 | Medium | Unbounded queries in projection, count accessor and export. | Confirmed | Projection: 67 ms per submission with one worker, 134 s for 2,000. Export at 5,001 submissions: 19 s and 746 MB. |
| P35 | Medium | **Failure notifications flood.** Every failure goes to every Super Admin on every poll, with no grouping by cause. | New | 2 per poll for ever for each of P13, P14 and P17; 12 for one dead session. |
| P36 | Medium | **Per-user ODK Central accounts** (`OdkUserService`, in use on Groundswell): each platform user is registered on Central with their plaintext password, kept in step on registration, role and password change, and added to the team's project. | New as a finding (round 1 called it dead) | The listener cannot be queued because it carries the password. The host decides "is the user logged in to Central" with a server-side request, which cannot see the browser's session. This exists only so the edit link works. |

Scale, small synthetic submissions (1.5 KB each as JSON; the real 453-field form is 12.6 KB each, about eight times more):

| Run | Stored before | New | Time | Downloaded | Peak memory | Outcome |
| --- | --- | --- | --- | --- | --- | --- |
| First pull | 0 | 2,000 | 53 s | 3.7 MB | 94 MB | Done, 7 s inside the default 60 s worker timeout |
| Process 2,000 | — | — | 134 s, one worker | — | 107 MB | 10,333 entities |
| Pull | 2,000 | 1 | 0.6 s | 3.7 MB | 88 MB | Done; everything downloaded again |
| Pull, default worker | 2,001 | 2,999 | 60 s | — | — | **Timed out**; 822 stored; repeats converge, each ending in a failure notification |
| Same, long timeout | 2,823 | 2,177 | 188 s | 9.3 MB | 166 MB | Done |
| Pull | 5,000 | 1 | 1 s | 9.3 MB | 146 MB | Done, then the worker exits: "Memory limit exceeded" (default 128 MB) |
| Pull, nothing new | 5,001 | 0 | 1 s | 9.3 MB | 129 MB | Same download for no work |
| Export | 5,001 | — | 19 s | — | 746 MB | Works only with no PHP memory limit |

Against D24 (1,000–2,000 submissions per project over its life): a steady trickle is fine in time. A first sync or a catch-up of about 2,000 sits on the timeout, and with real-sized submissions the memory limit would be reached at well under 5,000 (an estimate from the size ratio, not measured). Central can answer "what changed" in 0.02 s and 131 bytes.

Commands, as run:

| Command | Result | Recommendation |
| --- | --- | --- |
| `odk:poll-for-odk-data` | Works; no lock, no guard, not scheduled | Keep, rebuild on the staged ingestion |
| `odk:get-submissions-quietly` | Causes double projection on the next poll | Delete |
| `app:update-xlsform-drafts` | Works; each run toggles `live_needs_update` | Rename out of `app:`; fix with F10 |
| `app:generate-submissions` | Crashes: reads the workbook before the queued export has written it; builds its URL from a column that does not exist. Not environment-gated. | Move to dev tooling (#178) |
| `odk:test-csv-media-generation` | Calls a method that does not exist | Delete |
| `odk:trs` | Not run. Its first prompt defaults to "All" (delete every submission, flush the cache); its "specific" branch finds the form by title, which resolves to another team's form when titles match. | Delete |

### What is fix-in-place and what is not

| Area | Verdict |
| --- | --- |
| P1, P2, P30 | Fix now, on both lines (plan item C0) |
| Transport (token, timeouts, retries, one exception type) | Small extraction |
| Provisioning, publish hand-off, media upload | Targeted fixes inside the build and deploy work |
| Pull → store → media → project → host | Rebuild as staged steps with per-stage state |
| Export | Rebuild on the build's schema; decide its shape with D25 |
| Dataset lookups | Decide scope (D31); as shipped they are unusable |
| Entity lists on Central | Keep the transport; add a managed sync (D13) |
| Editing | Decide the route (D20); the current one is broken |

## Part 3. Filament package and reference app

Clicked through in a real browser as a platform admin, a second admin, a member of each of two teams and a user with no rights, against a copy of the reference app on MySQL and the real ODK Central. First pass as shipped; second pass with database notifications switched on.

### What is there

| Piece | State |
| --- | --- |
| `OdkLinkAdmin` plugin | Registers every resource and widget. No options. |
| Template resource (create wizard, view, edit wizard, list) | Works on the main path with one queue worker. Most off-path inputs give HTTP 500. |
| Choice list resource and entries tab | Lists every per-module copy; rows cannot be told apart. |
| Module and module-version resources | Raw rows from every template with no template or owner shown. |
| Dataset resource and its three tabs | Create and edit work; two tabs can delete templates; variables cannot be saved (F39). |
| Two dashboard widgets | Static text; the "no connection to ODK Central" alert has no condition and is always shown. |
| Team panel in the reference app | An empty dashboard. |
| Screens that do not exist | Team forms and their state, retrying a failed team deploy, publish, submissions, export, languages and locales, owners, import or queue status. |

No page took more than 1 s on local data. The template list runs 52 queries for 10 rows.

### Findings

| ID | Sev | Finding | Verdict | What was on screen |
| --- | --- | --- | --- | --- |
| U1 | High | Any failure on create that is not a Laravel validation error is a 500. | Confirmed | 500 for: no file, a text file, a CSV, no `survey` sheet, an empty sheet, every workbook ODK rejects, a duplicate title, ODK unreachable (after about 10 s). In production mode the admin sees only the toast "Error while loading page … Please try again later." The same rejected workbook through "Replace XLSForm" on the view page shows ODK's message properly. |
| U2 | High | The upload field has no required rule, accepted types or size limit. | Confirmed | No file: `Call to a member function getPathName() on null` on create and on view-page replace. A `.csv` uploads. A 6 MB file: "Error during upload", with no mention of size (PHP's 2 MB default). Pressing Enter in the title field submits the step. |
| U3 | High | Three replace paths that differ. | Confirmed | The list-page action cannot be used at all: HTTP 500, `getModalContent(): Return value must be of type View\|Htmlable\|null, array returned` (#124). The view-page action prefixes the platform's own errors with "ODK Returned the following error:". It allows a title change; the Central form id stays the old one. |
| U4 | High → **Critical** | No lock in the UI. | Confirmed, stronger | A second replace is accepted while the first import is queued or running. **With a single worker** the two chains interleave and the template is left with every unfiltered choice twice, removed questions and choices still present, an extra module, and nothing on screen. Two admins pressing within 300 ms of each other both saw "updated successfully". Delete during an import: a failed job and a failure notice about a template that no longer exists. |
| U5 | High | Delete on a dataset's "Populated by…" and "Used in…" tabs deletes the template. | Confirmed in full | Both templates and their forms on Central were deleted; the dataset was untouched. "New" on those tabs gives a 500 and leaves a template with no owner, file or Central form, whose view page is then a full-page 500. |
| U6 | High | No authorisation. | Confirmed | A user with no role and no team opened every admin resource and deleted a template. A team member did the same and ran Replace. Every team's data is visible to all of them. Tenant isolation in the (empty) team panel holds: other tenants return 404. |
| U7 | High | Deletes have no impact check. | Confirmed; one part changed | Stock "Are you sure you would like to do this?" everywhere. Deleting a template with three deployed team forms removes the local rows and the platform's Central form and **leaves the three team forms on Central**. The default "Global" version of a module can be deleted; the template then shows that module with 0 rows and no warning. Changed: a bulk delete with ODK down fails every record ("3 could not be deleted", no reason) instead of stopping half-way. |
| U8 | High | Choice list rows are indistinguishable. | Confirmed | The Template column is blank on every row; searching `crop_list` gives ten identical rows. |
| U9 | Medium | "New choice list" and `can_be_hidden_from_context`. | Confirmed | Create without a module version: 500 (NOT NULL). No control for the hidden-entries setting anywhere. The version select reads "Global crops" eight times with no template name, and is editable, so a list can be moved to another template. |
| U10 | Medium–High | Entries tab in the admin panel. | Confirmed | Both teams' private entries are listed with the global ones, unlabelled, with Edit and Delete. `maize` was created three times. Any string is accepted as a name. A rename saves with no warning. No filter field. |
| U11 | Medium | The "required dataset" select compares the wrong ids. | Confirmed exactly | Only the dataset of the team whose id equals the Platform's id is offered; datasets with no owner never. |
| U12 | Medium | Dataset unique rule. | Confirmed | Same name and team twice: 500. A team dataset named like a global one is wrongly rejected; the reverse is accepted. Hidden-field tampering in a tenant panel: not testable (no such screen). |
| U13 | Medium | No import status. | Confirmed | "XLSForm Template **Updated** … saved successfully" after a create. No processing or failed state in the list. The view page's "currently being processed" note never clears without a reload, and stays for ever with no worker. Success is never notified. Failures go to a table the shipped panel does not show: ten had accumulated unseen (U26). |
| U14 | Medium | "Available" has no confirmation or precondition and creates forms in the request. | Confirmed | Unticking withdraws nothing. Re-ticking does not retry forms whose deploy failed; nothing in the admin UI can. |
| U15 | Medium | Rendering the view page calls ODK and writes. | Changed | Only when the template has no stored Enketo id; then ODK being down is a full-page 500. A template with no sections cannot render (confirmed). |
| U16 | Medium | Edit wizard. | Confirmed | Step 1 tells the admin to upload a file and has no upload field. A required media file blocks saving anything else. The lookup attachment's "static file" toggle is on by default although the question reads from a dataset. Straight after create the wizard says "This form does not require any media files", because the import that finds them is still queued. |
| U17 | Medium | Module versions list. | Confirmed; one part refuted | Form column blank; team clones indistinguishable from global versions. Refuted: the upload field is hidden when editing a default version. A version can be created with no module, and re-pointed at another template's module. |
| U18 | Low–Medium | Module `name` is editable. | Confirmed; second half not reachable | Renamed with no rule or warning. "New" on the template's module tab cannot be reached in this app. |
| U19 | Medium | Widgets. | Confirmed, stronger | The alert is unconditional. The other widget addresses team users on the admin dashboard. |
| U20 | Medium | No `Platform` row. | Confirmed | Create is a 500; existing view pages are full-page 500s. |
| U21 | Low–Medium | "Next" on step 1 creates the template. | Confirmed | Nothing says so. |
| U22 | Medium → **High** | Unescaped HTML. | Confirmed with script execution on 2 of 4 routes | **Stored**: a template title containing an `onerror` handler ran script for every admin who opens "Edit Media & Data". **Reflected**: ODK's error text is rendered raw in the replace dialog, and a crafted workbook ran script there. Column headers and media file names were not exploitable through upload. |
| U23 | Low–Medium | N+1 queries. | Confirmed | 52 queries for 10 templates; not noticeable at this size. |
| U24 | Low | No translation layer. | Not tested (source property) | — |
| U25 | High | No test executes any action. | Confirmed by coverage | 9.1%; seven different 500s were found by pressing each action once. |
| U26 | Low → Medium | Notifications need host setup nothing documents. | Confirmed | With the bell enabled, a failure arrives about 10 s after the worker runs. |
| U27 | High | **A failed replace has already changed ODK Central.** The new workbook is sent to Central as the template's draft before the platform's own checks finish. | New | After a refused replace Central held the new version and title; the platform kept the old. Nothing shows the difference. |
| U28 | Medium–High | **The template title is the ODK form id.** | New | A second template with a title already in use: 500 after about 10 s (HTTP 409 from Central). The workbook's own `form_id` is ignored. No unique rule on the title. |
| U29 | Medium | **Workbooks with real problems are accepted silently**: no `module` column (everything lands in one module named after the file and a counter), a choice with no label, a language with no locale (the import then fails in the queue, F29). | New | "Saved successfully". |
| U30 | Medium | **A failed import looks like a finished one.** `processing` returns to 0; the template shows as ready, with strings or everything missing depending on where it failed. | New | Nothing. |
| U31 | Medium | **Failure notifications are raw exceptions**: SQL with the database host and name, absolute server paths, class names. No link to the template, no team name (three identical "failed to deploy" items for three teams). | New | Text an admin cannot act on, and should not see. |
| U32 | Medium | **Dataset screens**: a dataset that has variables cannot be deleted (500 on a foreign key). The section-mapping step offers every owner's datasets unlabelled, and saving writes the template's variables into a team's dataset. Saving that step at all needs a column no migration creates (F9); once the first attempt has half-saved, every later save of that template fails. | New | 500s. |
| U33 | Low–Medium | A choice entry with no labels (every team entry made outside the UI) cannot be edited: the dialog demands "at least 2 items" and shows no inputs. | New | — |
| U34 | Low | Nested "Bulk actions → Bulk actions → Delete selected" menu; the language-header error shows a mangled header instead of what was typed; "title is required" shown twice; navigation labels are raw model names with Templates last; "Available for use?", "Available to Platform users?" and "Make Template Available" for one thing. | New | — |

Double-clicks on action buttons are safe (the button is disabled during the request). Browser Back after create resubmits nothing.

### The stubs question

Unchanged by round 2, and now with more behind it:

- Groundswell still changes **no** admin resource file and overrides no package view. It adds policies and one relation manager.
- Round 2 confirmed 25 defects in the admin UI and found 8 new ones. Under the recorded step 7 decision (publish the UI as host-owned files, delete the plugin) each fix after publication would be a manual merge in every host.
- What hosts need from the admin side is configuration: authorisation, owner resolution, navigation, a hook after template save.
- All of Groundswell's own UI work is team-facing, branded, and built from the same few behaviours (part 5).

Recommendation, as in round 1: keep the admin UI as runtime code behind a plugin with options; offer thin stubs (a class extending the package class) only on request; ship team-facing UI as components and actions a host composes into its own pages, each taking the owner explicitly and each with an "other tenant gets 403/404" test. This reverses a recorded decision and is D1 and D2.

### The reference app as a test host

It did its job in this run only after throwaway additions: MySQL, seeded languages, four users, two extra teams, a `teams` column, database notifications. To be a credible host permanently (plan item C13a) it needs those committed in proper form, synthetic fixture workbooks, a fake ODK Central for UI tests, a team panel with one plain page per team component, and a host `TeamResource` in the admin panel carrying the owner-forms relation manager.

## Part 4. Evidence runs

### The post-publish runbook, actual against predicted

Round 1 listed 28 steps to run against a real ODK Central, each with a prediction. Results:

| # | Step | Predicted | Actual |
| --- | --- | --- | --- |
| 0 | `migrate:fresh --seed` on MySQL | Fails (three migrations) | **Refuted**: passes. Missing columns confirmed later. |
| 1 | Create teams | App user is project manager | Confirmed (P1) |
| 2 | Stop Central during team creation | Team with no project | Not tested (Central must not be stopped) |
| 3 | Link sections, deploy drafts | Fails on a fresh schema | Confirmed; needed four schema changes and tinker |
| 4 | Two draft submissions | Works | Works |
| 5 | Publish | Works; `live_needs_update` true again | Confirmed; also two active version rows, `odk_version_id` = the draft's |
| 6 | Publish again, no changes | Duplicate rows possible | Changed: a new Central version each time; duplicate rows when Central has no draft |
| 7 | Full submission | Geopoint missing; processor may run before the photo | Geopoint missing: confirmed. Nested repeats, zeros and `select_multiple` correct. Processor before photo: only on a `sync` queue |
| 8 | List that cannot be resolved | Job fatals, never retried | Confirmed, plus an empty root per failure |
| 9 | Photo arrives after the poll | Never fetched | Confirmed |
| 10 | Two polls at once, 20 new | Duplicates or key failures | 21 households for 20 submissions; one pull crashed on the shared file |
| 11 | Edit on Central | Tree doubled; photo twice | Confirmed: 2 trees, one more photo per edit |
| 12 | Processor throws once | Extra tree per attempt | Confirmed |
| 13 | Reject one, delete one on Central | No change | Confirmed |
| 14 | Delete locally, edit on Central | Pull fails every poll | Confirmed; newer submissions still get in |
| 15 | Template v2, one v1 and one v2 submission | v1 loses the renamed value | Confirmed; also lost both nested rows. Two new defects on the way (F26b, F27) |
| 16 | Version published directly on Central | Nothing after it ingested | Confirmed for older entries; newer ones get in |
| 17 | Enketo edit, return route, timezone, guest | Lands on `/`; wipe; guest succeeds or 500s | All confirmed; edit page itself broken (P31). Real save in Enketo not driven |
| 18 | Other team's lookup record | Present | Confirmed |
| 19 | Entity list missing on Central | Published without it | Confirmed on Central only |
| 20 | Platform session invalidated | Fails for up to 20 hours | Confirmed; a draft deploy is the only thing that recovers it |
| 21 | 503 during a pull | Missing attachments | Not tested (no proxy) |
| 22 | Worker restarted mid-job | Duplicate tree | Confirmed for processing; a killed pull loses a photo for good |
| 23 | 5,000 submissions | Everything downloaded; timeout or memory | Confirmed; table in part 2 |
| 24 | Archive just after an upload | Never polled | Confirmed |
| 25 | Delete a form with submissions | Central form deleted, local delete fails | Confirmed. Soft-deleted team: not testable |
| 26 | Export | Duplicates, missing columns | Confirmed and worse (P32) |
| 27 | `ODK_URL` unset | Connection errors per form | Confirmed |
| 28 | Quiet pull, then poll | Double projection | Confirmed |

24 of 29 steps measured. Of the predictions tested, one was refuted (step 0), four changed in detail (6, 7, 14, 16) and the rest held.

Things done by hand during the run that an admin could not do from the application: delete an orphan form on Central; create lookup records and set a dataset's key and label; attach languages to teams; link sections (the UI save fails); attach a static file so a template could be replaced; `queue:retry` after fixing a cause; restore a soft-deleted submission; insert a missing version row; switch Web Forms off on a form; clear the cached token; re-open an archived form; re-project a wiped submission.

### The executable scenario

`packages/odk-link-core/tests/Unit/Scenarios/PostPublishIngestionScenarioTest.php` now has 24 steps, each asserting the **correct** behaviour, against a fake ODK Central (`tests/Support/FakeOdkCentral.php`) whose responses were rewritten to the shapes recorded from the real one: newest-first feed, the full `__system` block, edits that keep `__id`, deletions that vanish, GeoJSON locations, the attachment list and its 404. All fixtures are synthetic.

- Default run: 4 steps run and pass (store and project; repeat poll; zero kept; nested repeats, zeros and `select_multiple`); 20 are skipped, each naming its finding. Core suite: 243 passed, 20 skipped.
- `ODK_SCENARIO_RUN_KNOWN_DEFECTS=1 vendor/bin/pest tests/Unit/Scenarios`: the 20 fail, each for the reason measured against the real Central.
- Steps and findings: 4, 5, 17, 18 (P8); 6 (P13); 7 (P11); 8, 22 (P15, D12); 9, 19 (P14); 10, 20 (P9); 11 (P3); 12 (P2); 14, 15 (P12); 16 (P5); 21 (P10); 23 (P20); 24 (P16).
- Not expressible against a fake: the shared temporary file crash (P5), a killed worker (P12c), processor-before-media on a `sync` queue (P12d), scale (P25). These stay in the real-Central script planned under C13a.
- When a finding is fixed its `skip` is removed and the step becomes a regression test.

### Suites, static analysis and coverage on a fresh checkout

| | Core | Filament | Reference app |
| --- | --- | --- | --- |
| `composer install` | Clean | Clean | Clean |
| Tests (SQLite) | 242 pass, 9 skipped (before the scenario was extended; now 243 and 20) | 17 pass | 22 pass, 1 todo |
| PHPStan | 0 errors; baseline ignores 103 | 0 errors; baseline ignores 8 | Not configured |
| Pint | Pass | Pass | Pass |
| Line coverage | 36.4% | 9.1%; 32 of 51 files at 0% | Not measured |

- **Scenario steps with known defects switched on**: 3 pass, 9 fail, on SQLite and on MySQL alike.
- **The SQLite suite runs with foreign keys off** (Testbench's default). With them on, 4 core tests fail on SQLite.
- **The core suite cannot be pointed at MySQL** by environment or `phpunit.xml`; both `TestCase` classes fix the connection. With that edited and the harness unchanged: 121 fail, 118 of them because teardown drops `teams` before the tables that reference it. With a fresh schema per test: 239 pass, 3 fail, all three test-writing problems (a SQLite-specific message, an unordered `pluck` compared in order, a test that drops a referenced table).
- **Zero-coverage lines include every line that uses a missing column** (`is_draft` on deploy and publish, `order` in `extractSections()`), which is why F9 went unnoticed.
- **Six passing tests assert a defect as the expected result**, among them "getSubmissions throws when the form version is unknown" (P13), the two guest-route controller tests (P2) and the name-only join tests (P3). `ModelsTest` covers 19 of 29 models and checks only that a table exists.
- **No test** re-imports a template, runs the full import chain, builds a workbook, deploys, publishes, or executes any Filament action.

## Part 5. Groundswell as evidence

Read from the local checkout; its suite was not run (no `vendor/` in that checkout). Nothing client-specific is reproduced here.

### What the host calls, and what the design must answer

109 app and test files use the package namespace. Round 1's list of the de-facto API holds. Calls that the round-1 target design had **no answer** for:

| Host need | How Groundswell does it today | Needed in the redesign |
| --- | --- | --- |
| "Something this form depends on has changed" | Writes `draft_needs_update = true` directly from about 15 places (locations, farms, optional modules, choices, translations) | A public "mark stale" action for a form or an owner |
| Refresh host-built modules just before a deploy | `Team::localiseXlsforms()` called inside its own deploy job | A hook before the build, or a documented call order |
| Teams add their own questions | A team-only "Local Context" module with no template module behind it, edited row by row | An owner-only module, and row-level add, edit and delete |
| Duplicate a locale; choose a team's languages and its active locale per language | Direct model and pivot writes | Actions for each |
| Blank translation template as well as a filled one | Two export modes | An option on the export |
| Download the generated workbook | Uses the export class directly | "Download build file" |
| Repair version rows after a change made directly on Central | Its own command (marked "TODO: move into package?") | A reconcile action; and ingestion that does not stop on an unknown version |
| ODK Central accounts and project membership for platform users | `OdkUserService` through hooks on `User` and `TeamMembership` | A decision (D20), then either a designed feature or removal |
| A platform-managed entity list | 1,186-line service on `OdkDatasetService`: create the list and its properties, push, edit, delete, restore and bulk-create entities, and adopt entities created on Central by submissions, under a lock | A generic managed-entity-list sync in the core; about 400–500 of those lines are generic |
| Draft state with "includes changes up to <time>" | `draftState()`, `draft_snapshot_at` | The form state must expose the build time and when an operation started |

Other evidence:

- **No package view is overridden and no admin resource is changed.** The app registers six policies for package models and a `Gate::before`.
- **Polling is not scheduled.** See P21.
- **The host's processor** only marks pilot data as test data, then saves the submission, which re-enters the model's hooks.
- **Workarounds for package behaviour**: global `Model::unguard()`; `withoutGlobalScopes()` in 10 places; per-team dataset names; a cache lock and transaction around entity adoption after a duplicate-adoption race; a try/catch around Central account creation so that registration survives a Central outage.
- **Optional modules are identified by a form-title substring and a list of module names in the host's config**: identity by name (F5) reaching into host configuration.

### Volume

| Piece | Lines | Of which generic (estimate) |
| --- | --- | --- |
| Team choice entries | 542 | ~250 |
| Translations | 1,689 | ~485 core, ~700 UI |
| Draft testing ("Initial Pilot") | 604 | ~250 |
| Question-text editing | 726 | ~300 |
| Optional modules | 371 | ~200 |
| Admin owner-forms relation manager | 87 | 87 |
| Submissions | 1,113 | ~550 |
| Farm entity sync (not counted in round 1) | 1,515 | ~400–500 |
| Host module builders (not counted in round 1) | 355 | The contract only |
| Central user accounts (not counted in round 1) | ~110 | All, if kept |
| **Total** | **~7,100** | **~2,900** |

Round 1 said about 5,200 and 2,400. Its own table re-measures at 5,132, so that estimate held; the three extra rows are what it missed. A further 1,615 lines of console commands repair or backfill package data.

### What the host's code implies for open decisions

| Decision | Implied |
| --- | --- |
| D4 (do teams change structure?) | In template modules they change label and hint text only. They add, edit and delete whole questions and lists only inside a team-only module. |
| D13 (entity lists: who is the source?) | Both. The platform creates and manages the list; Central holds the values and also creates entities from submissions. |
| D19 (locales per language per team) | Several may exist; one is active per language. |
| D20 (who edits submissions?) | Platform users, each with a Central account the platform created. |
| D21 (app users) | Only the shared one exists today. |
| D22 (old answers after a rename) | The host's own view already suffers from "current rows, not the submission's version". |
| D23 (owner deleted) | No behaviour exists. Soft-deleted teams keep live projects and forms on Central. |
| D25 (`select_multiple` booleans) | The host's export and data dictionary rely on the per-choice variables. |

## Part 6. What round 1 got wrong

| Round 1 said | Round 2 found |
| --- | --- |
| Migrations `016`, `018`, `027` fail on MySQL | They pass. The "foreign key" in `018` was never created; see F39. |
| F7: imports do not set `draft_needs_update` | A re-import sets it on every form, by accident. Everything else in F7 holds. |
| F8: a double-click runs two uploads | Two failures and the form's file is lost. Two uploads happen in the early-release window. |
| F11: `trigger` and `parameters` never exported; `bind::` columns stripped; an unknown language is silently dropped | `parameters` is exported; `bind::` columns are kept under a mangled name; a language with no default locale fails the import. |
| F12: ODK rejects a form with blank labels | Central accepts it. Enumerators see blank questions. |
| F18: a `/` in the title breaks the path; concurrent builds may lose the `entities` sheet | Neither happened. |
| F23: a doubled pivot row makes the toggle need two clicks | One click removes both. |
| F3: the foreign-key failure applies everywhere | Only on the core's schema; Groundswell's is `SET NULL`. |
| F2: host-built "Local" versions escape because their module id is NULL | Groundswell's builders now set the module id. |
| P5: overlapping pulls can attach the wrong file | Observed as a crashed pull. |
| P12(d): the processor can run before media | Only on a `sync` queue. |
| P13, P14: nothing after the bad entry is ingested | Newer entries are; older ones are blocked. The fake Central in the scenario test orders the feed the wrong way round. |
| P29 and "entity lists: nothing is wired": `OdkDatasetService`, `OdkUserService`, `HasOdkCentralAccount` are dead | All three are in production use on Groundswell. |
| `app:generate-submissions` posts to a live form | It crashes before posting. |
| L36: Central rejects a form with a missing choice label | Only when every entry of a list is blank in all languages and the question has a choice filter. Otherwise it is accepted or only warned about. |
| L42: `end group` rows are offered for translation | Not through the core's export on `dev`. |
| U7: a bulk delete stops half-way when ODK is down | Every record fails cleanly, with no reason given. |
| U15: every render of the view page calls ODK | Only when the template has no stored Enketo id. |
| U17: the upload is always shown on a module version | Hidden when editing a default version. |
| U22: HTML injection through column headers and media file names | Not exploitable through upload. The title and ODK's error text are, and script ran. |
| Team-facing volume about 5,200 lines | About 7,100, counting entity sync, module builders and Central accounts. |

## Not tested, and why

| Item | Why |
| --- | --- |
| Central stopped or returning 5xx, latency (steps 2, 21; P22's partial failure) | No proxy; containers were not to be stopped. Deferred by agreement. |
| A real save in Enketo and its redirect back to the app; editing in Web Forms | The browser could not be given a Central login safely. The server side of an edit was exercised over REST. |
| A soft-deleted owner (L22, L38; part of P17 and F13) | The reference `Team` has no `SoftDeletes`. |
| Translation upload (L44–L48) | No importer exists in either package. |
| P12(b) through the core | Needs a form with two attachment questions. The 404 itself was measured on Central. |
| P23 through the core | Measured on Central only. |
| `or_other` through an import | Only the list-page Replace accepts it; the same code line was reached another way. |
| `odk:trs` | Destructive default; its form lookup was checked by query. |
| Scale with real-sized submissions and with attachments; S3 storage | Estimated from sizes; no S3 disk. |
| U24 (no translation layer); session expiry in the wizard; U12's tenant-panel tampering | Source property; not run; no such screen. |
| The Groundswell suite | Its checkout has no `vendor/` and was treated as read-only. |
| Real data shapes on staging (how often NULL filters and same-named lists occur) | No anonymised database copy. The scrubbed Central data and the code were used instead. |

## Environment and what was left behind

- ODK Central v2026.3.1 (local Docker), MySQL 8.4.13, PHP 8.4, reference app served by Valet; a second copy of the reference app in a worktree for the UI run.
- Throwaway additions, none committed: five scratch migrations in `apps/reference/database/migrations-scratch/`; a seed script, workbook generator, submission generator and helper scripts under `apps/reference/storage/app/private/b-review/`; recordings of Central responses under `apps/reference/storage/app/private/e2e-recordings/`.
- Databases: `odk_link_reference` (5,001 submissions on one form; one form whose Central form was deleted on purpose, so each poll there fails), `odk_link_formdef` (several templates corrupted on purpose), `odk_link_ui`.
- ODK Central: project 1 (the anonymised client data) was only read. Projects created by the run are named `Laravel- …`, `FormDef- …`, `UiRun- …`, `probe-main` and `formdef-direct`. Project 4 no longer exists: the P1 test deleted it.
