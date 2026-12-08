# Hotfix requirements ledger

**Status**: In Progress

Written 2026-11-27 as part B1 of [2026-11-27-package-review-and-redesign.md](2026-11-27-package-review-and-redesign.md). **Updated 2026-12-01** after part B was re-run against MySQL, a real ODK Central and the local Groundswell checkout: rows L55–L80 added, four rows corrected, the Owner column renumbered to the items of [2026-12-01-part-c-redesign.md](2026-12-01-part-c-redesign.md), and a section added on what was measured on `dev`. Every row is open. A row is closed when the C item that owns it merges with a passing test named in the Status column.

## What this is

The `staging-hotfix-20261026` branch and the Groundswell app (`stats4sd/groundswell_platform`) fixed problems found in real use. That code is not ported to `dev`. This file records what those fixes established, so the redesign cannot lose it.

- **Sources covered**: every non-merge package commit `e048b4b..b436265`; `Hot_Fix_List.xlsx` rows (app PRs #68–#85); app PRs #86–#88; the "not fixed" notes in the app's own plan files; from 2026-12-01, the app's own tests of package behaviour (read from the local checkout at `7f4a2bd`) and the round 2 review. No newer hotfix exists: the staging branch tip is still `b436265`.
- **Hotfix tests** are cited as `file › title` and live on `origin/staging-hotfix-20261026` under `tests/`. App tests live in the app repo under `tests/Feature/`.
- **Cause** refers to the six causes in the plan: 1 no canonical choice list, 2 template-wide relations include team versions, 3 identity by name or nullable key, 4 side effects in model events that writes bypass, 5 `processing` used as a lock, 6 no rule for locale inheritance or a missing owner. "Feature" means new behaviour, not a defect.
- **Kind**: *Rule* must hold in the new design and needs a test. *Feature* must be re-implemented. *Disappears* exists only because of a cause the redesign removes; the row stays so the removal is checked, and the test named is the one proving the underlying behaviour still holds.

## Adding a row

A hotfix made on the staging branch after 2026-11-27 gets a row here in the same week: the rule in one sentence, the PR and commit, the test that shows it. It is not ported as code.

## Ledger

### Choice lists in the generated form

| ID | Requirement | Kind | Source | Cause | Owner | Status |
| --- | --- | --- | --- | --- | --- | --- |
| L01 | A choice that appears in a list is exported with its labels, whichever module the list is used in. | Rule | `9d124c2`, `e8d6e05`; app #71, #79; `XlsformChoicesExportTest › exports the labelled entry when same-named lists hold the same entry…`, `› does not pick an entry that only has blank placeholder rows…`, `› fills each locale from whichever same-named entry has text for it`, `› exports the labels of the complete entry when a newer duplicate only holds blank rows…` | 1 | C1 | Open |
| L02 | An entry with no label in any language is still exported (ODK reports it; see L31). A locale with no text for an entry is exported blank, never borrowed from another language. | Rule | `e8d6e05`; `XlsformChoicesExportTest › still exports an entry that has no label in any list`, `› leaves a locale blank when no same-named entry has text for it` | 1 | C1, C4 | Open |
| L03 | Choices are exported in template (file) order, not alphabetical. | Rule | `9d124c2`; app #71; `XlsformChoicesExportTest › exports choices in template order, with entries added later by the team last` | 1 | C1 | Open |
| L04 | Entries added by a team come after the global entries of the list, including after a template re-import. | Rule | `3177aac`; app #71; `XlsformChoicesExportTest › exports team entries after the global ones even when the global entries were recreated later` | 1, 3 | C1 | Open |
| L05 | An entry a team removed from its context is left out of that team's generated form, its choice-list media attachments and `getOwnedEntries`. | Rule | `ea6885f`; app #73; `XlsformChoicesExportTest › leaves out an entry the owner removed from context but keeps the others in the list`, `› leaves removed entries out of getOwnedEntries` | 1 | C1 | Open |
| L06 | A removal applies only to the team that made it. | Rule | `XlsformChoicesExportTest › does not apply a removal made by another team` | 1 | C1 | Open |
| L07 | A removal applies to the list as the team sees it: the entry is gone wherever that list is used in the form, and a team-added entry with the same name is gone too. It does not affect an entry with the same name in a different list. | Rule | `ea6885f`; app #68; `XlsformChoicesExportTest › leaves out the entry from every same-named list when it was removed in only one copy`, `› leaves out a team-owned entry that has the same name as a removed entry`, `› does not leave out an entry with the same name in a different list` | 1 | C1 | Open |
| L08 | Removing or restoring an entry marks the team's forms as needing a new draft. | Rule | app #73 (`ChoiceListSiblingService::toggleRemoved`) | 4 | C1, C3 | Open |
| L09 | A list used in several modules is shown to a team as one list, and an edit, addition, deletion or removal made once applies everywhere it is used. | Disappears (C1: one list row) | app #68 (`ChoiceListSiblingService`, `choice-lists:sync-removed-entries`), app plan `2026-10-19-choice-list-duplicate-names` | 1 | C1 | Open |
| L10 | Editing a team entry without changing its name succeeds. Renaming it to a name another entry of the same team already uses in that list is rejected. | Rule | app #81 (`ChoiceListEntryResource` unique rule) | 1, 3 | C1 | Open |
| L11 | The admin choice-list screen and the team choice-list screen act on the same data. Today an admin edit reaches one copy only. | Rule | found in review of app `AdminPanelProvider` vs package `ChoiceListResource` | 1 | C1 | Open |

### Template upload and Replace XLSForm

| ID | Requirement | Kind | Source | Cause | Owner | Status |
| --- | --- | --- | --- | --- | --- | --- |
| L12 | Re-importing a template changes only template-owned (global) content. Team-owned module versions, their rows, lists and entries are untouched. | Rule | `253ebc5` (PR #162); app #75; `XlsformTemplateImportScopeTest › limits the template import scope to the global versions`, `PrepareSurveyRowPathsTest › walks all global versions of a template together and leaves team-owned copies alone`; app `ReplaceXlsformKeepsTeamVersionsTest` | 2 | C1, C2 | Open |
| L13 | Import cleanup never deletes rows of another template (the old cleanup deleted every empty choice list in the database). | Rule | `253ebc5`; Codex B4 | 2 | C2 | Open |
| L14 | After a re-import every existing team form picks up the change: new modules are attached and the form is marked as needing a new draft, without waiting for an unrelated save. | Rule | `253ebc5` (`syncTeamFormsWithTemplate`); app #75 | 4 | C2 | Open |
| L15 | A module added to the template is inserted in each team form directly after the module that precedes it in the template (after that module's local version if it has one, with room left for its own local version; first if it is first). Modules the form already has do not move, and a team's own re-ordering is kept. | Rule | `253ebc5`; `XlsformSyncInsertOrderTest` (6 tests) | 4 | C1, C2 | Open |
| L16 | Importing the same file twice keeps the ids of all global choice entries, with or without a cascade filter, so team-locale strings and removals linked to them survive. | Rule | `f9d12cb` (PR #164); app #78; `XlsformTemplateChoicesImportTest › keeps the ids of all global entries when the same choices are imported twice`, `› keeps a team locale language string linked to the same entry after a second import and cleanup`, `› keeps the ids of entries with a cascade filter, including the same name with different filters` | 3 | C1 | Open |
| L17 | An entry dropped from the file is deleted with its strings; a new one is inserted; an existing one has its properties updated. A team-owned entry with the same name is never matched or changed by the import. | Rule | `XlsformTemplateChoicesImportTest › deletes an entry removed from the file…`, `› updates the properties of an existing entry from the new file`, `› does not match or change a team-owned entry with the same name in the same list` | 3 | C1, C2 | Open |
| L18 | Default-language strings from the template file reach the entry wherever its list is used, on first import, on re-import of the same file and when the text changes. They are never written to a team-owned entry. A survey-row string is written to one row only. | Disappears for the "every same-named list" part (C1); Rule for the rest | `a9cd47e`, `dbc5add` (PR #181); `XlsformTemplateLanguageStringImportTest` (4 tests), `ImportAllLanguageStringsTest` (3 tests) | 1 | C1, C2 | Open |
| L19 | A global entry never ends up without its default-language strings while keeping team strings. | Disappears (C1: strings stored once) | `9d124c2`, `a9cd47e`; `AddMissingChoiceListStringsTest` (7 tests); app repair R1 | 1 | C1 | Open |
| L20 | A module's `can_be_extended` / `can_be_replaced` flags are set from the file only when the file has a `localisable_module` column; otherwise values set in the admin panel are kept. | Rule | `e32757c`; `XlsformModuleImportTest` (3 tests) | — | C2 | Open |
| L21 | A team form's replaceable module is swapped for that form's own local version, never a same-named local version from another template. A module that cannot be replaced stays on its global version. | Rule | `e32757c`; app #71 (repair R2); `XlsformLocaliseModulesTest` (2 tests); Codex B10 | 3 | C1 | Open |
| L22 | Syncing a form with its template works when the owning team has been soft-deleted (or the rule becomes: such forms are skipped, see L38). | Rule | `29243b2` (PR #163); app #77 | 6 | C4 | Open |
| L23 | "Replace XLSForm" behaves identically from the template list and from the template view page, with the same validation and the same guard while an import is running. | Rule | `80b95d2`; issue #124; app #71 | — | C2 | Open |
| L24 | Team clones of a module version have a defined relationship to a template re-import. Today they are snapshots that never receive new or changed questions. | Rule (decision needed in B2) | app plan `2026-11-09-prune-stale-rows-on-replace-xlsform`, "out of scope" | 2 | C1 | Open |
| L25 | A team form is never switched to an empty local version. | Rule | app plan `2026-11-09…` hardening note; app issue `2026-10-28-empty-local-farm-info-module-version`; repair R3 | 3 | C1, C6 | Open |
| L26 | A renamed choice entry keeps its team strings where the file gives a stable way to recognise it; otherwise the limitation is documented. | Rule (decision needed in B2) | app plan `2026-11-11-keep-choice-entry-ids…`, "unavoidable without a stable identifier" | 3 | C1 | Open |

### Form settings

| ID | Requirement | Kind | Source | Cause | Owner | Status |
| --- | --- | --- | --- | --- | --- | --- |
| L27 | `instance_name` and `default_language` are read from the template's settings sheet on upload, in any column order; missing or blank gives null; a new file without the value clears it; a file with no settings sheet keeps the stored values; no other template column is touched. | Feature | `f7f5fe5`, `6ad9f3c`; app #72; `XlsformTemplateSettingsTest` (9 tests); `MigrationsTest` (2 tests) | Feature | C1, C2 | Open |
| L28 | The generated form uses the template's `instance_name` expression when every question it references is in the form (in any module the form uses). Otherwise it uses the default and logs the missing questions. | Feature | `f9fc720`; `XlsformInstanceNameResolverTest` (8 tests), `XlsformSettingsExportTest › exports the template instance_name…`, `› exports the default instance_name…` | Feature | C2 | Open |
| L29 | `default_language` is exported only when the form has a language of that name; otherwise it is left out with a logged warning. The settings row is identical on every call within one build. | Feature | `f9fc720`; `XlsformSettingsExportTest` (4 tests); Codex B13 | Feature | C2 | Open |

### Build and deploy

| ID | Requirement | Kind | Source | Cause | Owner | Status |
| --- | --- | --- | --- | --- | --- | --- |
| L30 | Only one build-and-deploy runs per form at a time. Starting a second one while the first is active does nothing. A claim left by a dead worker expires (15 minutes on the hotfix line). The claim is released on every failure path and held through publish. | Rule | `002b832` (PR #170); app #85; app `Jobs/DraftClaimTest` (20 tests), `Jobs/ProcessingFlagResetTest` | 5 | C3 | Open |
| L31 | An edit saved while a deploy is running leaves the form marked as needing a new draft. | Rule | `002b832` (`draft_snapshot_at`, flag cleared at snapshot time) | 5 | C3 | Open |
| L32 | A form exposes its draft state to the host: current, updating, outdated, not deployed, with the time of the deployed snapshot. | Feature | `002b832` (`draftState`, `DRAFT_STATE_*`, `draft_snapshot_at`); app `InitialPilot` | Feature | C3 | Open |
| L33 | Opening a page never builds or deploys forms as a side effect. Deploying a team's outdated drafts is one explicit action that queues one job. | Rule | app #85 (`DeployTeamDraftForms`, `Team::claimDraftForms`) | 4, 5 | C3, C6 | Open |
| L34 | `XlsformDraftWasDeployed` is dispatched when a draft deploy completes. PR #170 stopped this by clearing the flag with a raw update. | Rule | found in review of `002b832` | 4 | C3 | Open |
| L35 | The publish failure path and template deploys use the same lock as form deploys. | Rule | found in review of `002b832` (`PublishXlsformOnOdkCentral::failed`, `XlsformTemplate`) | 5 | C3 | Open |
| L36 | When ODK Central rejects a form for a missing choice label, the user is told which list, which entries and which languages. Measured 2026-12-01: Central v2026.3.1 rejects only when every entry of a list is blank in all languages and the question has a choice filter; other blanks are accepted, so the build must find them itself (L81). | Feature | `e8d6e05` (`ChoiceLabelDiagnostics`); `ChoiceLabelDiagnosticsTest` (5 tests) | Feature | C3 | Open |
| L37 | Two jobs never race on the same generated file. | Disappears (C3: single claim) | `e8d6e05` (`XlsformFileSupersededException`, 5-minute sibling window); app `DeployJobGuardsTest` | 5 | C3 | Open |
| L38 | A form whose owner no longer exists (including a soft-deleted team) fails a deploy quietly with a clear log line, not an error notification storm. | Rule | `e8d6e05` (`XlsformOwnerMissingException`); app #79 | 6 | C4 | Open |
| L39 | A draft deploy does not flip `live_needs_update` or announce a publish. | Rule | found in review (`live_needs_update = ! live_needs_update`); Codex B8 | 4 | C3 | Open |

### Languages and translations

| ID | Requirement | Kind | Source | Cause | Owner | Status |
| --- | --- | --- | --- | --- | --- | --- |
| L40 | In a generated form, a team locale shows the team's own text where it has some; otherwise the default locale's text of the same language; otherwise blank. Never another language. Applies to every text type (label, hint, messages), survey rows and choices, and choice-list attachments. Media columns do not fall back. Stored data is not changed. | Rule | `df3a7cf` (PR #168); app #83; `DefaultLocaleFallbackTest` (10 tests) | 6 | C4 | Open |
| L41 | The translation file a team downloads lists only the module versions its form uses (default versions when there is no form), with each question and choice once, without other teams' rows, and without entries the team removed. | Rule | `3eac9df` (PR #169); app #84; app `TranslationExportScopeTest` (10 tests); `XlsformTemplateImportScopeTest › still reaches the team versions through the plain template relations` | 2 | C1, C5 | Open |
| L42 | `end group` and `end repeat` rows are not offered for translation, and strings uploaded for them are ignored. (Not reproduced through the core export on `dev`, which lists only rows that already have a string; the rule still binds the new export and the import.) | Rule | `a2b943d`; app #87 (`XlsformTemplateLanguageImport::isEmptyWhen`, repair R4) | — | C5 | Open |
| L43 | A choice used in several modules is translated once. | Disappears (C1) | app issue `2026-11-19-translation-file-duplicate-choice-entries` | 1 | C1, C5 | Open |
| L44 | A translation upload accepts only rows that belong to the uploading team's form. Today it accepts ids from other teams' versions, and one app test (`TranslationExportScopeTest › a file made before the scope change still passes the upload check`) asserts that looser behaviour; it is not carried. | Rule | found in review of app `XlsformTemplateLanguageImport`; app plan `2026-11-19…`, "deferred" | 2 | C5 | Open |
| L45 | A locale's "processing" state always ends: it is released once per import on success, failure and retry, and cannot go below zero or stay stuck. | Rule | app #82 (`LocaleImportCounter`, notify jobs) | 4 | C5 | Open |
| L46 | Uploading a file with blank cells over existing translations warns the user with a count before anything is overwritten, and lets them go back. Only files added in the current save are imported. | Feature | app #87 (`TranslationUploadInspector::blankOverExistingCount`) | Feature | C5 | Open |
| L47 | When a translation import completes, the affected module-version locales are marked up to date, the team's forms are marked as needing a new draft, and the user is notified with a link to test the form. | Rule | app `NotifyUserThatLanguageImportIsComplete`; app #85 | 4 | C5 | Open |
| L48 | A queued translation import does not serialise whole template models. | Rule | app plan `2026-10-29-translation-import-and-form-generation-fixes`, phase 1 (not built) | — | C5 | Open |
| L49 | Reference columns in the translation file are visibly read-only. | Rule | app issue `2026-11-17-…reference-columns-look-editable` | — | C5 | Open |

### Host operations on module versions

| ID | Requirement | Kind | Source | Cause | Owner | Status |
| --- | --- | --- | --- | --- | --- | --- |
| L50 | A host can give a team its own editable copy of a module and switch the team's form to it, keeping the module's position. | Feature | app `HddsHints`, `InformedConsent` (`cloneForOwner` + pivot detach/attach) | Feature | C1, C6 | Open |
| L51 | A host can select and re-order the optional modules of a team's form. | Feature | app `OptionalModules` (pivot `sync` with `order`) | Feature | C6 | Open |
| L52 | A host can supply the content of a local module (Groundswell: locations, farm info) through a defined contract, and the form build uses it. | Feature | app `LocationsModuleBuilder`, `FarmInfoModuleBuilder`, `Team::localiseXlsforms` | 3 | C6 | Open |

### Schema

| ID | Requirement | Kind | Source | Cause | Owner | Status |
| --- | --- | --- | --- | --- | --- | --- |
| L53 | Every column and table the core's code uses is created by the core's own migrations (`xlsform_versions.is_draft` exists only in the app's copy; `xlsforms.has_locales` and `locale_xlsform` exist nowhere). A host does not copy package migrations by hand. | Rule | Codex B7; app `database/migrations/03_*`–`05_*` | — | C1 | Open |
| L54 | Migrations run on MySQL as well as SQLite (`016`, `018`, `027` fail on MySQL). | Rule | `apps/reference/README.md`, "Known package issues" | — | C1 | Open |

### Added 2026-12-01

From the Groundswell app's tests of package behaviour (rules the hotfix line already enforces, not recorded before) and from defects first seen in the round 2 run (review ids in the Source column). The second kind are requirements the redesign must meet although no hotfix exists for them.

| ID | Requirement | Kind | Source | Cause | Owner | Status |
| --- | --- | --- | --- | --- | --- | --- |
| L55 | A template import that fails at any step releases the template's lock, so a new upload is possible, and leaves the template as it was before the import. | Rule | app `Jobs/ProcessingFlagResetTest` (6 tests); review F3, F15 (a failed import left choices without labels) | 5 | C2 | Open |
| L56 | A new version of a template can always be uploaded, whatever the state of its file attachments: not yet linked, linked to a dataset, or no longer needed by the new file. | Rule | review F26 (a, b, d) | — | C2 | Open |
| L57 | Edits made to a form while a deploy holds the claim do not extend the claim. | Rule | app `Jobs/DraftClaimTest` | 5 | C3 | Open |
| L58 | Publishing a form whose draft is already current publishes only: no rebuild, no second deploy. After a publish the draft state and its time are unchanged. Publishing again with nothing changed creates no new version on ODK Central. | Rule | app `Jobs/DraftClaimTest`; review F38 | 5 | C3 | Open |
| L59 | The test link and QR code for a draft are shown only while that draft is current, never for an outdated or expired one, together with the time the draft was built. | Rule | app `PlaceAdaptations/InitialPilotTest` | Feature | C3 | Open |
| L60 | A deploy that did not finish tells the user so. | Rule | app `PlaceAdaptations/InitialPilotTest`, `Jobs/DeployTeamDraftFormsTest` | 5 | C3 | Open |
| L61 | The first draft built after a template change contains the template's new modules. | Rule | review F27 | 4 | C3 | Open |
| L62 | Failure notifications: a failed template import tells the administrators; a failed deploy tells the user who started it, or the administrators when there is none; a failed pull names the form and its owner; long messages are shortened; one cause produces one notification, not one per attempt per recipient. | Rule | app `Jobs/JobFailureNotificationTest` (10 tests); review P35 | — | C2, C3, C9 | Open |
| L63 | A template import gives the same result with one queue worker or several. | Rule | review F15 (5 of 5 first imports failed with two workers) | 5 | C2 | Open |
| L64 | A deploy that fails after the form was created on ODK Central can be run again and completes. The user is shown the first cause, not a later "already exists". | Rule | review F30 | 5 | C3 | Open |
| L65 | Rows with no module keep their identity when rows are added or removed elsewhere in the workbook. | Rule | review F28 | 3 | C2 | Open |
| L66 | A question name is unique across the whole form. Names produced by host-built and team-only modules cannot collide with another module's question; a clash is reported before the form is built. | Rule | app `Services/LocationsModuleBuilderTest`, `FarmInfoModuleBuilderTest` | 3 | C1 | Open |
| L67 | Saving with no change does not mark forms as needing a new draft. Giving a team its own variant does not either, until it differs. | Rule | app `PlaceAdaptations/HddsHintsTest`, `InformedConsentTest` | 4 | C3 | Open |
| L68 | A team form that does not contain a question deploys without that question's file attachment. | Rule | review F26 (c) | — | C3 | Open |
| L69 | A team sees the default locales and the locales it created, never another team's. | Rule | app `SurveyLanguages/TranslationEntryTableTest` | 6 | C4 | Open |
| L70 | A locale can be duplicated: strings, completion status and uploaded files are copied; a running import is not. | Feature | app `SurveyLanguages/TranslationEditFormTest` | Feature | C4 | Open |
| L71 | A team locale's "needs updating" state covers every template, whenever the locale or the template was created, and is not raised by re-importing an unchanged file. | Rule | review F12, F33 | 6 | C4 | Open |
| L72 | A translation upload reads text from the target locale's column by its heading, not its position. A missing target column and rows that are not in the template are reported. | Rule | app `SurveyLanguages/TranslationImportTest` | — | C5 | Open |
| L73 | Nothing from a translation upload is saved until the user confirms. A rejected file is removed; a rejected replacement keeps the earlier file. | Rule | app `SurveyLanguages/TranslationUploadFlowTest` | — | C5 | Open |
| L74 | The core works on a host that has done only the documented setup: no global `Model::unguard()`, no undeclared model attribute, no hand-seeded tables. A missing precondition is reported by name. | Rule | review F29, F31, part 0; app `AppServiceProvider` (`Model::unguard()`) | — | C1 | Open |
| L75 | A change made by one team marks only that team's forms as needing a new draft, and a deletion marks them as an addition does. | Rule | review F35 | 4 | C3 | Open |
| L76 | The reference columns of a team's translation file are the default languages that team selected; all the template's languages when there is no team. | Rule | app `SurveyLanguages/TranslationExportTest` | 6 | C5 | Open |
| L77 | The translation file can be downloaded blank or with the existing translations filled in. | Feature | app `SurveyLanguages/TranslationExportTest`, `TranslationEditFormTest` | Feature | C5 | Open |
| L78 | A team can add, edit and delete its own questions and choice lists in a module that belongs only to that team, and the form build includes it. | Feature | app `ContextQuestions`, `WithXlsformModuleVersionQuestionEditing`, `Team::localContextModuleVersion` | Feature | C6 | Open |
| L79 | A user who may view but not deploy sees no deploy action and is told who to ask. | Rule | app `PlaceAdaptations/InitialPilotTest` | — | C6 | Open |
| L80 | A platform-managed entity list: one list per team; each property sent once; entities created on ODK Central by submissions are adopted once, also under a concurrent refresh, and never from another team; a failed sync changes nothing; the lock is always released. | Rule (if decision D13 puts the sync in the core) | app `Services/OdkFarmEntity*Test` (5 files, 38 tests) | — | C10 | Open |
| L81 | A form with a label missing in any of its languages (after fallback, L40) is refused before it is sent, with the items listed. ODK Central accepts such forms. | Rule (decision D10) | review F12; Central probe | 6 | C3 | Open |

Not added as rows: the post-publish defects (review P1–P36). They are not hotfix behaviour, and each is held by a step of the executable scenario in `packages/odk-link-core/tests/Unit/Scenarios/`, which is skipped by default and loses its skip in the plan item that fixes it.

### Measured on `dev`, 2026-12-01

What the round 2 run saw for rows that could be exercised in the reference app (MySQL, real ODK Central). "Open" means the defect the row guards against was reproduced on `dev`, so the redesign has to supply the behaviour; it is not a change of the row's status.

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
| App `UpdateXlsformVersionsFromOdkCentral` | A repair for form versions changed directly on ODK Central. Replaced by ingestion that does not stop on an unknown version and a reconcile action (plan item C9). |

## Coverage check

All 19 non-merge commits `e048b4b..b436265` are cited above: `9d124c2` `e32757c` `3177aac` `80b95d2` `f7f5fe5` `6ad9f3c` `f9fc720` `ea6885f` `253ebc5` `29243b2` `f9d12cb` `e8d6e05` `083ea20` `df3a7cf` `3eac9df` `002b832` `a2b943d` `a9cd47e` `dbc5add`.

App PRs cited: #68, #71, #72, #73, #74, #75, #76, #77, #78, #79, #80, #81, #82, #83, #84, #85, #86, #87, #88.

App test files cited (2026-12-01): `ReplaceXlsformKeepsTeamVersionsTest`, `DraftClaimTest`, `DeployTeamDraftFormsTest`, `InitialPilotTest`, `DeployJobGuardsTest`, `ProcessingFlagResetTest`, `JobFailureNotificationTest`, `TranslationExportScopeTest`, `TranslationExportTest`, `TranslationImportTest`, `TranslationUploadFlowTest`, `TranslationEditFormTest`, `TranslationEntryTableTest`, `DuplicateChoiceListsTest`, `HddsHintsTest`, `InformedConsentTest`, `LocationsModuleBuilderTest`, `FarmInfoModuleBuilderTest`, `OdkFarmEntity*Test`.
