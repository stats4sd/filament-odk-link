# Hotfix requirements ledger

**Status**: In Progress

Revised 2026-12-21. [Part B](2026-11-27-package-review-and-redesign.md) established the original behaviours. The [HTML decisions](../ODK%20Link%20Target%20Design.html#decisions) and [revised design](2026-11-27-target-design.md) govern the target. L01–L81 retain their ids and sources. L82–L102 cover new design guarantees and measured failures. No implementation is complete.

## What this is

The `staging-hotfix-20261026` branch and the Groundswell app (`stats4sd/groundswell_platform`) fixed problems found in real use. That code is not ported to `dev`. This file records what those fixes established, so the redesign cannot lose it.

- **Sources covered**: every non-merge package commit `e048b4b..b436265`; `Hot_Fix_List.xlsx` rows (app PRs #68–#85); app PRs #86–#88; the "not fixed" notes in the app's own plan files; from 2026-12-01, the app's own tests of package behaviour (read from the local checkout at `7f4a2bd`) and the round 2 review.
- **Hotfix tests** are cited as `file › title` and live on `origin/staging-hotfix-20261026` under `tests/`. App tests live in the app repo under `tests/Feature/`.
- **Cause** refers to the six causes in the plan: 1 no canonical choice list, 2 template-wide relations include team versions, 3 identity by name or nullable key, 4 side effects in model events that writes bypass, 5 `processing` used as a lock, 6 no rule for locale inheritance or a missing owner. "Feature" means new behaviour, not a defect.
- **Owner** is the [Part C](2026-12-01-part-c-redesign.md) milestone responsible for final proof. Earlier milestones test their own part. Replace Open with the passing test name when the owning change merges. Only explicitly retired rows need no test.
- **Source** names historical evidence, including obsolete class names and tests. Where behaviour changed, test the requirement column. L02, L07, L20, L35, L40–L47, L65 and L69–L76 reflect changed rules for validation, collisions, modules, operations and languages. L70 is retired. Extension variants are out of scope.

## Adding a row

No further old-line development is planned. Record newly discovered requirements here with evidence and a delivery milestone. Do not port the staging implementation.

## Ledger

### Choice lists in the generated form

| ID | Requirement | Kind | Source | Cause | Owner | Status |
| --- | --- | --- | --- | --- | --- | --- |
| L01 | A choice that appears in a list is exported with its labels, whichever module the list is used in. | Rule | `9d124c2`, `e8d6e05`; app #71, #79; `XlsformChoicesExportTest › exports the labelled entry when same-named lists hold the same entry…`, `› does not pick an entry that only has blank placeholder rows…`, `› fills each locale from whichever same-named entry has text for it`, `› exports the labels of the complete entry when a newer duplicate only holds blank rows…` | 1 | C6 | core `Unit/Forms/Build/XlsformWriterTest › writes each list once, whichever modules use it` (C6) |
| L02 | Keep missing text visible during inspection. Never fill it from another language. L81 blocks deployment of missing required labels, superseding the old blank-label export test. | Rule | `e8d6e05`; `XlsformChoicesExportTest › still exports an entry that has no label in any list`, `› leaves a locale blank when no same-named entry has text for it` | 1 | C6 | core `Unit/Forms/Build/XlsformWriterTest › leaves a missing text blank and never fills it from another language`, `Unit/Forms/Build/FormBuilderTest › refuses a form with a blocking problem and writes nothing` (C6) |
| L03 | Choices are exported in template (file) order, not alphabetical. | Rule | `9d124c2`; app #71; `XlsformChoicesExportTest › exports choices in template order, with entries added later by the team last` | 1 | C6 | core `Unit/Forms/Build/XlsformWriterTest › writes choices in template order` (C6) |
| L04 | Team choices follow template choices, including after re-import. | Rule | `3177aac`; app #71; `XlsformChoicesExportTest › exports team entries after the global ones even when the global entries were recreated later` | 1, 3 | C6 | core `Unit/Forms/Build/XlsformWriterTest › writes the owner's choices after the template's, also after a re-import` (C6) |
| L05 | Omit a hidden choice from the resolved form, generated workbook, choice-list CSV and translation input. | Rule | `ea6885f`; app #73; `XlsformChoicesExportTest › leaves out an entry the owner removed from context but keeps the others in the list`, `› leaves removed entries out of getOwnedEntries` | 1 | C6 | core `Unit/Forms/Build/XlsformWriterTest › leaves a hidden choice out of the workbook`, `Unit/Forms/Build/ChoiceListCsvTest › leaves a hidden choice out of the choice-list CSV and adds the owner's` (C6). The resolved form is C4's. Owed: the translation input, which is C7's own test |
| L06 | A removal applies only to the team that made it. | Rule | `XlsformChoicesExportTest › does not apply a removal made by another team` | 1 | C4 | core `Unit/Actions/OwnerChoicesTest` (C4) |
| L07 | Hiding a choice applies across every use of that list, without affecting other lists. Reject or report a collision on the same choice name and filter under D7, preserving distinct cascade filters. | Rule | `ea6885f`; app #68; `XlsformChoicesExportTest › leaves out the entry from every same-named list when it was removed in only one copy`, `› leaves out a team-owned entry that has the same name as a removed entry`, `› does not leave out an entry with the same name in a different list` | 1 | C4 | core `Unit/Actions/OwnerChoicesTest` (C4) |
| L08 | Hide and restore mark only that team's affected forms as possibly out of date. | Rule | app #73 (`ChoiceListSiblingService::toggleRemoved`) | 4 | C4 | core `Unit/Actions/OwnerChoicesTest` (C4) |
| L09 | Every module using a template list reaches the same choices. A team sees one list and an edit once applies everywhere. | Rule | app #68 (`ChoiceListSiblingService`, `choice-lists:sync-removed-entries`), app plan `2026-10-19-choice-list-duplicate-names` | 1 | 7b | Open |
| L10 | Editing a team entry without changing its name succeeds. Renaming it to a name another entry of the same team already uses in that list is rejected. | Rule | app #81 (`ChoiceListEntryResource` unique rule) | 1, 3 | C4 | core `Unit/Actions/OwnerChoicesTest` (C4) |
| L11 | The admin and team screens use the same list with the correct owner permissions. | Rule | found in review of app `AdminPanelProvider` vs package `ChoiceListResource` | 1 | 7b | Open |

### Template upload and Replace XLSForm

| ID | Requirement | Kind | Source | Cause | Owner | Status |
| --- | --- | --- | --- | --- | --- | --- |
| L12 | Re-import changes only template content. Preserve owner variants, rows, lists, choices and text even when a template parent disappears. | Rule | `253ebc5` (PR #162); app #75; `XlsformTemplateImportScopeTest › limits the template import scope to the global versions`, `PrepareSurveyRowPathsTest › walks all global versions of a template together and leaves team-owned copies alone`; app `ReplaceXlsformKeepsTeamVersionsTest` | 2 | C3 | core `Unit/Imports/Template/OwnerContentProtectionTest` (C3) |
| L13 | Import cleanup never deletes rows of another template (the old cleanup deleted every empty choice list in the database). | Rule | `253ebc5`; Codex B4 | 2 | C3 | core `Unit/Imports/Template/SweepScopeTest` (C3) |
| L14 | After a changed import, sync active forms and mark them as possibly out of date. Do not deploy or republish automatically. | Rule | `253ebc5` (`syncTeamFormsWithTemplate`); app #75 | 4 | C3 | core `Unit/Imports/Template/FormSyncOnImportTest` (C3) |
| L15 | Insert a new module after its template predecessor, first if it has none. Preserve the team's existing selection and order. Newly optional modules start excluded. | Rule | `253ebc5`; `XlsformSyncInsertOrderTest` (6 tests) | 4 | C3 | core `Unit/Actions/SyncFormWithTemplateTest` (C3) |
| L16 | Re-import preserves choice ids, hidden choices and team text, including repeated names distinguished by non-empty filters and choices with an empty filter. | Rule | `f9d12cb` (PR #164); app #78; `XlsformTemplateChoicesImportTest › keeps the ids of all global entries when the same choices are imported twice`, `› keeps a team locale language string linked to the same entry after a second import and cleanup`, `› keeps the ids of entries with a cascade filter, including the same name with different filters` | 3 | C3 | core `Unit/Imports/Template/ChoiceIdentityTest`, `Unit/Imports/Workbook/ChoiceFilterKeyTest` (C3) |
| L17 | Remove absent template choices from the active definition and update retained ones. Preserve owner additions, dependent owner data and historical build definitions. | Rule | `XlsformTemplateChoicesImportTest › deletes an entry removed from the file…`, `› updates the properties of an existing entry from the new file`, `› does not match or change a team-owned entry with the same name in the same list` | 3 | C3 | core `Unit/Imports/Template/ReplacementTest` (C3) |
| L18 | Import template text once per item, field and language. Each module sees the same choices. Never write template text to an owner choice. | Rule | `a9cd47e`, `dbc5add` (PR #181); `XlsformTemplateLanguageStringImportTest` (4 tests), `ImportAllLanguageStringsTest` (3 tests) | 1 | C3 | core `Unit/Imports/Template/TextsTest` (C3) |
| L19 | A repeat import cannot silently strip a retained choice's source label while keeping its team text. Report missing source content. | Rule | `9d124c2`, `a9cd47e`; `AddMissingChoiceListStringsTest` (7 tests); app repair R1 | 1 | C3 | core `Unit/Imports/Template/TextsTest › removes the template text of a blanked label, keeps the owner's and reports it` (C3) |
| L20 | Admin settings govern optional and replaceable modules. Re-import ignores `localisable_module` even when present. This replaces the historical flag rule. | Rule | `e32757c`; `XlsformModuleImportTest` (3 tests) | — | C3 | core `Unit/Imports/Template/ModuleSettingsPreservedTest`, `Unit/Actions/SetModuleSettingsTest` (C3) |
| L21 | Use only this team's replacement for this template's module. Fixed modules keep template content. | Rule | `e32757c`; app #71 (repair R2); `XlsformLocaliseModulesTest` (2 tests); Codex B10 | 3 | C4 | core `Unit/Models/XlsformSyncWithTemplateTest`, `Unit/Actions/ModuleReplacementTest` (C4) |
| L22 | Skip inactive owners safely during template sync, including soft-deleted owners. | Rule | `29243b2` (PR #163); app #77 | 6 | C3 | core `Unit/Imports/Template/FormSyncOnImportTest › passes over the forms of an archived team and of a team that is gone, and still imports` (C3) |
| L23 | "Replace XLSForm" behaves identically from the template list and from the template view page, with the same validation and the same guard while an import is running. | Rule | `80b95d2`; issue #124; app #71 | — | 7a | Open |
| L24 | Keep replacements unchanged on re-import. Flag changed base content and offer discard under D5. | Rule | app plan `2026-11-09-prune-stale-rows-on-replace-xlsform`, "out of scope" | 2 | C4 | core `Unit/Actions/ModuleReplacementTest`, `Unit/Scenarios/FormResolutionScenarioTest` (C4) |
| L25 | Refuse empty replacements without changing the active content. | Rule | app plan `2026-11-09…` hardening note; app issue `2026-10-28-empty-local-farm-info-module-version`; repair R3 | 3 | C4 | core `Unit/Actions/ModuleReplacementTest` (C4) |
| L26 | A renamed choice entry keeps its team strings where the file gives a stable way to recognise it; otherwise the limitation is documented. | Rule | app plan `2026-11-11-keep-choice-entry-ids…`, "unavoidable without a stable identifier" | 3 | C3 | core `Unit/Imports/Template/ReplacementTest › retires a renamed choice that has an owner's wording, keeps that wording and says so`; limitation documented in the core README (C3) |

### Form settings

| ID | Requirement | Kind | Source | Cause | Owner | Status |
| --- | --- | --- | --- | --- | --- | --- |
| L27 | `instance_name` and `default_language` are read from the template's settings sheet on upload, in any column order; missing or blank gives null; a new file without the value clears it; a file with no settings sheet keeps the stored values; no other template column is touched. | Feature | `f7f5fe5`, `6ad9f3c`; app #72; `XlsformTemplateSettingsTest` (9 tests); `MigrationsTest` (2 tests) | Feature | C3 | core `Unit/Imports/Template/SettingsTest` (C3) |
| L28 | The generated form uses the template's `instance_name` expression when every question it references is in the form (in any module the form uses). Otherwise it uses the default and logs the missing questions. | Feature | `f9fc720`; `XlsformInstanceNameResolverTest` (8 tests), `XlsformSettingsExportTest › exports the template instance_name…`, `› exports the default instance_name…` | Feature | C6 | core `Unit/Forms/Build/XlsformWriterTest › writes the template's instance_name when every question it names is in the form`, `› leaves instance_name out and records the missing questions` (C6) |
| L29 | `default_language` is exported only when the form has a language of that name; otherwise it is left out with a logged warning. The settings row is identical on every call within one build. | Feature | `f9fc720`; `XlsformSettingsExportTest` (4 tests); Codex B13 | Feature | C6 | core `Unit/Forms/Build/XlsformWriterTest › writes default_language only for a language of the form`, `› writes the same settings row every time for one build` (C6). "Left out" is read as "never a language the form lacks": the form's first language is written with a warning (C6 design, question 16) |

### Build and deploy

| ID | Requirement | Kind | Source | Cause | Owner | Status |
| --- | --- | --- | --- | --- | --- | --- |
| L30 | Deploy and publish share a form lock from queueing through draft restoration. Concurrent starts are refused, failed runs release the lock and abandoned runs expire. | Rule | `002b832` (PR #170); app #85; app `Jobs/DraftClaimTest` (20 tests), `Jobs/ProcessingFlagResetTest` | 5 | C6 | core `Unit/Actions/DeployDraftTest › refuses a second deploy or a publish while one is queued or running`, `Unit/Jobs/DeployDraftJobTest › releases the lock when it fails`, `Unit/Central/ConcurrentDeployTest` (two MySQL connections) (C6). Expiry is C2's `Unit/Operations/TakeoverTest` and `CloseExpiredOperationsTest` |
| L31 | An edit after the build snapshot leaves the stale hint set, even if the earlier deploy succeeds. | Rule | `002b832` (`draft_snapshot_at`, flag cleared at snapshot time) | 5 | C6 | core `Unit/Jobs/DeployDraftJobTest › leaves the form marked when it is edited after the snapshot` (C6) |
| L32 | Expose draft and live state, current operation, stale hint, last error and deployed snapshot time from local data. | Feature | `002b832` (`draftState`, `DRAFT_STATE_*`, `draft_snapshot_at`); app `InitialPilot` | Feature | C6 | core `Unit/Forms/FormStateTest` (C6) |
| L33 | Opening a page never deploys forms. An explicit owner action queues work for changed drafts with each form protected by its build lock. | Rule | app #85 (`DeployTeamDraftForms`, `Team::claimDraftForms`) | 4, 5 | 7b | Open |
| L34 | Emit `FormDraftDeployed` after a successful draft deployment commits. | Rule | found in review of `002b832` | 4 | C6 | core `Unit/Jobs/DeployDraftJobTest › dispatches FormDraftDeployed after the completing transaction commits`, `› never dispatches FormDraftDeployed for a run that failed` (C6) |
| L35 | Publish failures release the build lock. Template checks run under the template import operation and never replace a team draft. | Rule | found in review of `002b832` (`PublishXlsformOnOdkCentral::failed`, `XlsformTemplate`) | 5 | C6 | core `Unit/Jobs/PublishFormJobTest › releases the build lock when publication fails`, `Unit/Scenarios/DeployAndPublishScenarioTest` step 7 (C6). In step 7 the workbook check is stood in for, so "the import touched no owner's project" is not proved there; that the check uses the platform's project only is C5's `Unit/Central/CentralWorkbookCheckerTest` |
| L36 | When ODK Central rejects a form for a missing choice label, the user is told which list, which entries and which languages. Measured 2026-12-01: Central v2026.3.1 rejects only when every entry of a list is blank in all languages and the question has a choice filter; other blanks are accepted, so the build must find them itself (L81). | Feature | `e8d6e05` (`ChoiceLabelDiagnostics`); `ChoiceLabelDiagnosticsTest` (5 tests) | Feature | C6 | core `Unit/Forms/Build/FormBuilderTest › names the list, the choices and the languages of a missing choice label`, `Unit/Central/DraftDeployerTest › fails with form_rejected_by_central when ODK Central cannot convert the workbook, and keeps what it said` (C6) |
| L37 | Two jobs never race on the same generated file. | Rule | `e8d6e05` (`XlsformFileSupersededException`, 5-minute sibling window); app `DeployJobGuardsTest` | 5 | C6 | core `Unit/Forms/Build/BuildFilesTest › never shares a generated file between two builds`, `Unit/Central/ConcurrentDeployTest › never shares a build or a version between two forms that are sent one inside the other` (C6) |
| L38 | A form whose owner no longer exists (including a soft-deleted team) fails a deploy quietly with a clear log line, not an error notification storm. | Rule | `e8d6e05` (`XlsformOwnerMissingException`); app #79 | 6 | C6 | core `Unit/Jobs/DeployDraftJobTest › fails quietly with owner_inactive when the owner is gone or inactive` (C6) |
| L39 | Draft deployment never announces publication. Compare the live and draft snapshots to determine whether they differ. | Rule | found in review (`live_needs_update = ! live_needs_update`); Codex B8 | 4 | C6 | core `Unit/Jobs/DeployDraftJobTest › never dispatches FormPublished`, `Unit/Forms/FormStateTest › says the live form differs from the draft by comparing the two builds` (C6) |

### Languages and translations

| ID | Requirement | Kind | Source | Cause | Owner | Status |
| --- | --- | --- | --- | --- | --- | --- |
| L40 | Resolve team text then template text in the same language for each field, including survey, choice and CSV text. Never borrow another language or change stored text during resolution. See L81. | Rule | `df3a7cf` (PR #168); app #83; `DefaultLocaleFallbackTest` (10 tests) | 6 | C4 | core `Unit/Actions/SetOwnerTextTest`, `Unit/Forms/FormResolverTest` (C4) |
| L41 | Export each question and choice in the finished team form once, including owner-only questions and excluding hidden choices, omitted modules and other owners' content. | Rule | `3eac9df` (PR #169); app #84; app `TranslationExportScopeTest` (10 tests); `XlsformTemplateImportScopeTest › still reaches the team versions through the plain template relations` | 2 | C7 | Open |
| L42 | `end group` and `end repeat` rows are not offered for translation, and strings uploaded for them are ignored. (Not reproduced through the core export on `dev`, which lists only rows that already have a string; the rule still binds the new export and the import.) | Rule | `a2b943d`; app #87 (`XlsformTemplateLanguageImport::isEmptyWhen`, repair R4) | — | C7 | Open |
| L43 | A choice used in several modules is translated once. | Rule | app issue `2026-11-19-translation-file-duplicate-choice-entries` | 1 | C7 | Open |
| L44 | Reject translation rows outside the uploading team’s form. The older `TranslationExportScopeTest › a file made before the scope change still passes the upload check` asserted looser behaviour. | Rule | found in review of app `XlsformTemplateLanguageImport`; app plan `2026-11-19…`, "deferred" | 2 | C7 | Open |
| L45 | A form translation operation always ends on success, failure or exhausted retries. No locale counter is needed. | Rule | app #82 (`LocaleImportCounter`, notify jobs) | 4 | C7 | Open |
| L46 | Uploading a file with blank cells over existing translations warns the user with a count before anything is overwritten, and lets them go back. Only files added in the current save are imported. | Feature | app #87 (`TranslationUploadInspector::blankOverExistingCount`) | Feature | C7 | Open |
| L47 | After confirmation store the text and source hash, mark affected forms only for actual changes and notify the user with a link to test. | Rule | app `NotifyUserThatLanguageImportIsComplete`; app #85 | 4 | C7 | Open |
| L48 | A queued translation import does not serialise whole template models. | Rule | app plan `2026-10-29-translation-import-and-form-generation-fixes`, phase 1 (not built) | — | C7 | Open |
| L49 | Reference columns in the translation file are visibly read-only. | Rule | app issue `2026-11-17-…reference-columns-look-editable` | — | C7 | Open |

### Host operations on modules

| ID | Requirement | Kind | Source | Cause | Owner | Status |
| --- | --- | --- | --- | --- | --- | --- |
| L50 | A host can copy a replaceable module into a team-edited replacement without changing its position. | Feature | app `HddsHints`, `InformedConsent` (`cloneForOwner` + pivot detach/attach) | Feature | C4 | core `Unit/Actions/ModuleReplacementTest`, `Unit/Listeners/HandleXlsformTemplateAddedTest` (C4) |
| L51 | A host can select and re-order the optional modules of a team's form. | Feature | app `OptionalModules` (pivot `sync` with `order`) | Feature | C4 | core `Unit/Actions/SetFormModulesTest` (C4) |
| L52 | A synchronous `BuildingForm` hook refreshes host-managed replacements before resolution. The build uses the refreshed questions. | Feature | app `LocationsModuleBuilder`, `FarmInfoModuleBuilder`, `Team::localiseXlsforms` | 3 | C6 | core `Unit/Jobs/DeployDraftJobTest › builds from what a BuildingForm listener wrote` (C6). Owed: the reference app's `Feature/Deploy/DeployAndPublishTest › builds the team's form with what this app's BuildingForm listener wrote` is written and has not been run |

### Schema

| ID | Requirement | Kind | Source | Cause | Owner | Status |
| --- | --- | --- | --- | --- | --- | --- |
| L53 | Fresh core migrations supply every domain column used by shipping code. Hosts publish the migration set without maintaining hand-written package schema patches. | Rule | Codex B7; app `database/migrations/03_*`–`05_*` | — | C2 | core `Schema/SchemaContractTest`, `Unit/Models/GuardingTest`; reference `Feature/Database/PublishedMigrationsTest` (C2a) |
| L54 | Migrate, roll back and migrate again on MySQL with foreign keys on. See the corrected F39 evidence below. | Rule | `apps/reference/README.md`, "Known package issues" | — | C2 | core `Schema/MigrationRoundTripTest`; reference `Feature/Database/PublishedMigrationsTest` (C2a) |

### Added 2026-12-01

From the Groundswell app's tests of package behaviour (rules the hotfix line already enforces, not recorded before) and from defects first seen in the round 2 run (review ids in the Source column). The second kind are requirements the redesign must meet although no hotfix exists for them.

| ID | Requirement | Kind | Source | Cause | Owner | Status |
| --- | --- | --- | --- | --- | --- | --- |
| L55 | A template import that fails at any step releases the template's lock, so a new upload is possible, and leaves the template as it was before the import. | Rule | app `Jobs/ProcessingFlagResetTest` (6 tests); review F3, F15 (a failed import left choices without labels) | 5 | C3 | core `Unit/Imports/Template/ImportFailureTest` (C3) |
| L56 | Template replacement works with unlinked, linked and obsolete attachment sources. Only a form requiring an unresolved attachment fails build validation. | Rule | review F26 (a, b, d) | — | C3 | core `Unit/Imports/Template/AttachmentDefinitionsTest` (C3) |
| L57 | Edits made to a form while a deploy holds the claim do not extend the claim. | Rule | app `Jobs/DraftClaimTest` | 5 | C6 | core `Unit/Jobs/DeployDraftJobTest › does not let an owner's edit extend or release the lock` (C6) |
| L58 | Publish a current draft without rebuilding it. Recreate the test draft from the same files with the same snapshot time. Repeat publish creates no new version. | Rule | app `Jobs/DraftClaimTest`; review F38 | 5 | C6 | core `Unit/Jobs/PublishFormJobTest › publishes the current draft without a new build`, `› restores the draft from the published version and keeps the snapshot time`, `› creates no version on a repeat publish` (C6, against the fake). Owed: real Central `RepeatPublishTest` in `apps/reference/tests/Central`, not written |
| L59 | The test link and QR code for a draft are shown only while that draft is current, never for an outdated or expired one, together with the time the draft was built. | Rule | app `PlaceAdaptations/InitialPilotTest` | Feature | 7b | Open |
| L60 | A deploy that did not finish tells the user so. | Rule | app `PlaceAdaptations/InitialPilotTest`, `Jobs/DeployTeamDraftFormsTest` | 5 | 7b | Open |
| L61 | The first draft built after a template change contains the template's new modules. | Rule | review F27 | 4 | C6 | core `Unit/Forms/Build/FormBuilderTest › includes a module the template gained since the last build`, `Unit/Scenarios/DeployAndPublishScenarioTest` step 7 (C6) |
| L62 | Failure notifications: a failed template import tells the administrators; a failed deploy tells the user who started it, or the administrators when there is none; a failed pull names the form and its owner; long messages are shortened; one cause produces one notification, not one per attempt per recipient. | Rule | app `Jobs/JobFailureNotificationTest` (10 tests); review P35 | — | C9 | Open |
| L63 | A template import gives the same result with one queue worker or several. | Rule | review F15 (5 of 5 first imports failed with two workers) | 5 | C3 | core `Unit/Imports/Template/WorkerCountTest`, `ConcurrentImportTest` (three deliveries on two connections; three real worker processes remain a release check) (C3) |
| L64 | A deploy that fails after the form was created on ODK Central can be run again and completes. The user is shown the first cause, not a later "already exists". | Rule | review F30 | 5 | C6 | core `Unit/Central/DraftDeployerTest › adopts the form Central already has after a crash and sends no second create`, `Unit/Jobs/DeployDraftJobTest › keeps the first failure on its own operation and completes on the second run` (C6, against the fake). Owed: real Central `InterruptedDeployTest` in `apps/reference/tests/Central`, not written |
| L65 | Reject missing or blank module keys with the affected rows listed. This supersedes generating module identities by position. | Rule | review F28 | 3 | C3 | core `Unit/Imports/Workbook/ModuleAssignmentTest` (C3) |
| L66 | A question name is unique across the whole form. Names produced by host-built and team-only modules cannot collide with another module's question; a clash is reported before the form is built. | Rule | app `Services/LocationsModuleBuilderTest`, `FarmInfoModuleBuilderTest` | 3 | C4 | core `Unit/Forms/FormValidatorTest`, `Unit/Actions/OwnerQuestionsTest` (C4) |
| L67 | Saving with no change does not mark forms as needing a new draft. Giving a team its own variant does not either, until it differs. | Rule | app `PlaceAdaptations/HddsHintsTest`, `InformedConsentTest` | 4 | C6 | core `Unit/Forms/Build/FormBuilderTest › reuses the draft build when nothing changed`, `Unit/Forms/Build/BuildInputsTest › gives an owner variant identical to the template's content the same hash` (C6) |
| L68 | Deploy only attachments required by resolved rows. Include the selected team-only modules and their files. | Rule | review F26 (c) | — | C6 | core `Unit/Forms/Build/AttachmentCollectorTest › collects only attachments a row of the form refers to`, `› includes the files an owner's module refers to`, `› drops the files of a module left out`, `Unit/Central/DraftDeployerTest › uploads nothing Central does not expect` (C6) |
| L69 | A team can select installed languages and see applicable template text and its own text. Other teams' overrides stay private. | Rule | app `SurveyLanguages/TranslationEntryTableTest` | 6 | C4 | core `Unit/Actions/SetOwnerLanguagesTest` (C4) |
| L70 | The previous UI copied locale strings, completion status and files when duplicating a locale. | Retired | app `SurveyLanguages/TranslationEditFormTest` | Feature | — | Retired — D19 removes locales |
| L71 | Each team text is compared with its own source hash regardless of creation order. Identical re-imports flag nothing. Stale text is still used. | Rule | review F12, F33 | 6 | C4 | core `Unit/Actions/SetOwnerTextTest` (C4) |
| L72 | Match all team language columns by heading and rows by natural key within the form. Report missing columns and out-of-scope rows. | Rule | app `SurveyLanguages/TranslationImportTest` | — | C7 | Open |
| L73 | Nothing from a translation upload is saved until the user confirms. A rejected file is removed; a rejected replacement keeps the earlier file. | Rule | app `SurveyLanguages/TranslationUploadFlowTest` | — | 7b | Open |
| L74 | The core works on a host that has done only the documented setup: no global `Model::unguard()`, no undeclared model attribute, no hand-seeded tables. A missing precondition is reported by name. | Rule | review F29, F31, part 0; app `AppServiceProvider` (`Model::unguard()`) | — | C2 | core `Unit/Models/GuardingTest`, `Unit/Host/HostConfigurationTest`; core and reference `Smoke/FreshInstallTest` (C2b) |
| L75 | A change made by one team marks only that team's forms as needing a new draft, and a deletion marks them as an addition does. | Rule | review F35 | 4 | C4 | core `Unit/Forms/OwnerContentTest` (C4) |
| L76 | Show read-only template reference text alongside one editable column per team language. The download always targets a team form. | Rule | app `SurveyLanguages/TranslationExportTest` | 6 | C7 | Open |
| L77 | The translation file can be downloaded blank or with the existing translations filled in. | Feature | app `SurveyLanguages/TranslationExportTest`, `TranslationEditFormTest` | Feature | C7 | Open |
| L78 | A team can add, edit and delete its own questions and choice lists in a private module. The resolved form includes it in the selected position. | Feature | app `ContextQuestions`, `WithXlsformModuleVersionQuestionEditing`, `Team::localContextModuleVersion` | Feature | C4 | core `Unit/Actions/OwnerModulesTest`, `Unit/Actions/OwnerQuestionsTest`, `Unit/Actions/OwnerChoiceListsTest` (C4) |
| L79 | A user who may view but not deploy sees no deploy action and is told who to ask. | Rule | app `PlaceAdaptations/InitialPilotTest` | — | 7b | Open |
| L80 | For an owner list delivered through Central, ensure properties once, adopt submission-created entities once even under concurrent refresh and exclude other owners. Failed sync leaves local state unchanged and releases its lock. | Rule | app `Services/OdkFarmEntity*Test` (5 files, 38 tests) | — | C8 | Open |
| L81 | List all required labels missing in any selected language after L40 resolution. Refuse the build before upload (D10). | Rule | review F12; Central probe | 6 | C4 | core `Unit/Forms/FormValidatorTest` (C4) |

### Added 2026-12-21

Design section numbers refer to the [revised target](2026-11-27-target-design.md). P and U numbers refer to the [round-two review](../code-reviews/2026-12-01-package-review-round-2.md). The executable scenario complements these rows. Retire old-route checks only with replacement coverage for route absence and normal ingestion of Central edits.

| ID | Requirement | Kind | Source | Cause | Owner | Status |
| --- | --- | --- | --- | --- | --- | --- |
| L82 | Enforce one form per owner and template, independent same-named lists across templates, generated owner keys, private template boundaries and morph aliases. Reject ungranted actions, forged owner ids, cross-team downloads and unsafe deletes. | Rule | D3, D6, design sections 1–3, U5–U7, P4, P17 | — | C2 | core `Unit/Models/FormUniquenessTest`, `ChoiceListIndependenceTest`, `OwnerKeyTest`, `PrivateTemplateTest`, `MorphAliasesTest`, `Unit/Authorization/AccessGateTest`, `Unit/Http/DownloadFileTest`, `Unit/Deletion/DeletionGuardTest`; reference `Feature/Authorization/ReferenceAuthorizerTest` (C2c) |
| L83 | An expired worker cannot complete, overwrite or unlock its successor. Dispatch failure leaves a recoverable operation. | Rule | A6, design section 3 | — | C2 | core `Unit/Operations/StaleWorkerTest`, `TakeoverTest`, `DispatchTest`, `ConcurrentStartTest` (C2c) |
| L84 | Private media is never publicly served. Remove the old submission-update route, unsafe commands and platform user account hooks. | Rule | P2, P24, P30, P36 | — | C2 | core `Unit/Storage/PrivateDiskTest`, `Unit/Http/DownloadFileTest`, `Unit/Http/RemovedRoutesTest`, `Unit/Console/CommandListTest`, `Architecture/RemovedClassesTest`; reference `Feature/Http/DownloadFileTest` (C2b) |
| L85 | Create root and repeat mappings automatically. Preserve permitted admin overrides, including two templates feeding the same table. | Rule | A8, U32 | — | C3 | core `Unit/Imports/Template/DataStructuresTest` (C3) |
| L86 | Support owner-only modules and replacements, ordered language choices and template language defaults for an unconfigured team. | Rule | A1–A4, D15 | — | C4 | core `Unit/Forms/FormResolverTest`, `Unit/Actions/SetOwnerLanguagesTest` (C4) |
| L87 | Concurrent or interrupted provisioning converges on one project and shared account. Creating an owner never calls Central. | Rule | P22, design section 6 | — | C5 | core `Unit/Central/ProjectProvisionerTest`, `Unit/Central/ConcurrentProvisioningTest`, `Unit/Central/NoProvisioningOnOwnerCreationTest`, `Unit/Central/AppUserProvisionerTest` (C5). Against the fake and two MySQL connections. On ODK Central v2026.3.1 (2026-12-22): reference `tests/Central/ProjectProvisioningTest` (one project for repeated requests, adoption by the marker after a lost local write, a deleted project refused) and `AppUserAccessTest` (the shared app user replaced once after "Revoke access"). Concurrent first requests and a stopped ODK Central are not shown on a real server |
| L88 | Recover an expired session once, bound GET retries and check remote state before repeating writes. Do not leak credentials. | Rule | P6, P20 | — | C5 | core `Unit/Central/CentralClientTest`, `Unit/Central/CentralSessionsTest`, `Unit/Central/ProjectProvisionerTest`, `Unit/Central/AppUserProvisionerTest`, `Architecture/CentralTransportTest`, `Architecture/AppUserTokenTest` (C5). Against the fake. On ODK Central v2026.3.1 (2026-12-22): reference `tests/Central/SessionRecoveryTest` (a read and a write each recover a dropped session with one sign-in). Bounded GET retries, a lost answer and the absence of credentials in logs are proved against the fake only |
| L89 | Changing generated CSV bytes or a referenced file changes build identity. Generated timestamps and version numbers alone do not. | Rule | Design section 6 | — | C6 | core `Unit/Forms/Build/BuildInputsTest › gives the same hash for the same form on another day, revision, operation and version`, `› changes when a generated CSV's bytes change`, `› changes when a referenced file changes` (C6) |
| L90 | Preserve historical schema, choice codes, labels, exclusions and mappings. Resolve owner-only repeats at build. A mapping-only change marks affected forms stale and creates a new version on the next explicit publish. | Rule | A8, P9, M1 | — | C6 | core `Unit/Forms/Build/BuildInputsTest › records in the manifest the codes, the owner's additions and the exclusions of its version`, `Unit/Forms/Build/FormBuilderTest › freezes the mapping in the build`, `Unit/Forms/Build/OwnerDataStructuresTest › gives an owner's repeat its own table and mapping`, `Unit/Jobs/PublishFormJobTest › publishes a new version after a mapping-only change`, `Unit/Scenarios/DeployAndPublishScenarioTest` step 8 (C6) |
| L91 | Authorise Collect for named published forms only. Test shared and enumerator modes, revocation and recovery after a partial publish. | Rule | P1, P18, D21 | — | C6 | core `Unit/Jobs/PublishFormJobTest › grants access to the named app users only`, `› resumes access and the draft after a crash`, with C5's `Unit/Central/FormAccessTest` and `Unit/Actions/RevokeAppUserTest` (C6, against the fake). Owed: real Central `AppUserAccessTest` in `apps/reference/tests/Central` on a form published by `PublishForm`, not written |
| L92 | Recheck scope on confirmation. A source changed after download cannot silently mark an old translation current. | Rule | A4, design section 5 | — | C7 | Open |
| L93 | CSV lists contain shared and requesting-team rows only. Explicitly link synced lists on every draft and refuse missing dependencies. | Rule | P3, P23, P33, A7 | — | C8 | Open |
| L94 | Pull new, revised and late submissions independently. Recover interrupted file downloads and flag unknown versions once without blocking other rows. | Rule | P5, P12–P14, P21 | — | C9 | Open |
| L95 | Atomically rebuild JSON records using the matching build, preserving zeros, nested parent keys, multi-select lists and location accuracy. Exclude rejected records. Delete removed submissions, records and files. | Rule | P8–P11, P15, P34 | — | C9 | Open |
| L96 | Host callbacks receive a stable identity, revision and change kind after records and files. Replay after a crash is safe with host deduplication. | Rule | P8, P12, design section 7 | — | C9 | Open |
| L97 | Close forms before the final pull, finish outstanding work, revoke credentials and retain authorised reads. Retry partial archive safely. Refuse deletion with submissions. | Rule | P19, D23 | — | C9 | Open |
| L98 | A removed choice still has an export column for historical builds. Expand multi-select lists at export using frozen definitions. | Rule | D25, P9, P32 | — | C10 | Open |
| L99 | Chunked export includes headings even for empty tables, parent keys, submission metadata, review state and historical variable names. | Rule | P26, P32 | — | C10 | Open |
| L100 | Team operations, entity lists, submissions, archive and export screens enforce owner and ability checks including direct action calls. | Rule | Design section 8, U6, U25 | — | 7c | Open |
| L101 | Submissions from `main_indicators_farmers` and `main_indicators_market_sellers` create distinct, traceable records in `main_indicators`. Remapping one template never moves existing records. Late arrivals and corrections use their original build mapping. | Rule | D3, M1, design sections 5–7 | — | C9 | Open |
| L102 | Host grants control panel access without a hard-coded staff role. Deny by default. Authorised platform admins see owner-labelled team customisations read-only. Reject direct edits unless the host grants extra permission. | Rule | D26–28, design section 8 | — | 7a | Open |

### Measured on `dev`, 2026-12-01

Historical results from MySQL and real Central before the December decisions. Names, statuses and expected behaviour in this section describe the original run only.

| Rows | Seen on `dev` |
| --- | --- |
| L03, L04 | Open. Choices are exported alphabetically; a team entry sorts among the global ones. |
| L05, L08 | Open. A hidden choice is in the team's form before and after any re-import; hiding it marks nothing. |
| L12, L24 | Open. A team's clone lost all its rows on the next re-import and was never refilled. |
| L13 | Open. Another template's empty lists were deleted. |
| L14, L15 | Open. A new module reaches a form only on an unrelated save, at the wrong position. |
| L16 | Open. 20 of 20 unfiltered entries got new ids on a re-import of the same file; 4 of 4 filtered ones kept theirs. |
| L19 | Open in a team clone (default labels lost for good); not reproduced on global versions with one worker. |
| L21, L25 | Open. One local version shared by two templates' forms; a form switched to an empty local version. |
| L27–L29 | Absent on `dev`: the generated form's instance name is the literal `"instance"` and it has no default language. |
| L30, L37 | Open. A double request lost the form's file; two uploads possible in the early-release window. |
| L34, L39 | Open. "Published" fires on every second draft deploy. |
| L40 | Open. No fallback; blank labels; Central accepts the form. |
| L41, L43 | Open. Another team's entry, hidden entries and one row per module copy in the translation file. |
| L42 | Not reproduced through the core export. |
| L22, L38 | Not testable in the reference app (its `Team` has no soft deletes). |
| L44–L49 | Not testable: `dev` has no translation import. |
| L53 | Open. Hit in order: `xlsform_versions.is_draft`, `datasets.primary_key`, `dataset_variables.order` and its unique key. |
| L54 | Changed. The three migrations do **not** fail on MySQL; the defects are different (a foreign key that is never created, a column that is NOT NULL by a typo, `migrate:rollback` failing). The row stands as "migrate and roll back cleanly on MySQL". |

### Not carried

| Source | Why |
| --- | --- |
| `083ea20` (test factory namespace) | Solved differently on `dev` by the `tests/Database` rename. |
| App repair and backfill commands: `odk:repair-form-deploy-issues` R1–R4, `odk:backfill-template-settings`, `choice-lists:sync-removed-entries` | Repair data shapes that the redesigned schema cannot produce, on a database that is rebuilt at cutover. |
| App #74 (farmer name in farm entity labels), the reversed farm batch in #71 | Client-specific. Stays in the app. |
| App #76, #80, #86, #88 | Docs only. |
| App `Console/RepairFormDeployIssuesTest` (23 tests), `BackfillTemplateSettingsTest` (6 tests) | Tests of the repair commands above. |
| App `UpdateXlsformVersionsFromOdkCentral` | External publishing is unsupported. Flag unmatched versions and continue the pull. No reconciliation action. |

## Coverage check

All 19 non-merge commits `e048b4b..b436265` are cited above: `9d124c2` `e32757c` `3177aac` `80b95d2` `f7f5fe5` `6ad9f3c` `f9fc720` `ea6885f` `253ebc5` `29243b2` `f9d12cb` `e8d6e05` `083ea20` `df3a7cf` `3eac9df` `002b832` `a2b943d` `a9cd47e` `dbc5add`.

App PRs cited: #68, #71, #72, #73, #74, #75, #76, #77, #78, #79, #80, #81, #82, #83, #84, #85, #86, #87, #88.

App test files cited (2026-12-01): `ReplaceXlsformKeepsTeamVersionsTest`, `DraftClaimTest`, `DeployTeamDraftFormsTest`, `InitialPilotTest`, `DeployJobGuardsTest`, `ProcessingFlagResetTest`, `JobFailureNotificationTest`, `TranslationExportScopeTest`, `TranslationExportTest`, `TranslationImportTest`, `TranslationUploadFlowTest`, `TranslationEditFormTest`, `TranslationEntryTableTest`, `DuplicateChoiceListsTest`, `HddsHintsTest`, `InformedConsentTest`, `LocationsModuleBuilderTest`, `FarmInfoModuleBuilderTest`, `OdkFarmEntity*Test`.
