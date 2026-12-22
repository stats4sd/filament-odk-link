# Test fixtures

Synthetic inputs for the test suite. Nothing here comes from a real form, team, place or server.

The `.xlsx` files and the files under `workbooks/attachments/` are written by `generate-xlsx-fixtures.php` (`php tests/fixtures/generate-xlsx-fixtures.php` from the package directory). Regeneration is content-stable, not byte-stable: an `.xlsx` is a zip that records when it was written, so the script leaves a file alone when its cells already hold what it would write. A re-run with no change to the script changes no file. `tests/Unit/Fixtures/WorkbookFixturesTest.php` checks the workbooks against this page.

None of the fixtures depends on a model or a table.

## Workbooks built in a test

A case that is not worth a committed file is built or edited in the test, in a temporary file that is removed when the process ends:

- `tests/Support/WorkbookBuilder.php` writes a workbook from rows of `header => value`. `WorkbookBuilder::small()` is the valid workbook the malformed fixtures below are made from; a test replaces a sheet to break one thing. `sheet()` takes raw cells for duplicate or blank headers, a value starting with `=` is written as a formula, and `withMacros()` adds a VBA project part.
- `tests/Support/WorkbookEditor.php` opens a copy of an existing workbook and changes cells by header and row, adds or removes rows, columns and sheets. `save()` with no edit gives the same cells in different bytes: a re-saved workbook, with another checksum.
- `tests/Support/WorkbookHelpers.php` has the functions the workbook tests share: `workbookPath()`, `parseWorkbook()`, `workbookIssues()`, `workbookErrorCodes()`, `workbookIssue()`. They pass the language tags `en`, `fr`, `fr-SN` and `es` to the parser as installed; no table is read.

## Text fixtures

- `lookup.csv`: a small CSV with a header row, embedded newline and UTF-8 BOM, for `HelperService::importCsvFileToCollection()`.
- `submission.json`: one OData submission row, including the system fields `HelperService::getOdkVariablesToIgnore()` strips.

## Small workbooks (pre-redesign import tests)

- `valid-form.xlsx`: single language. Modules `demographics` and `repeats`, one row with no module, a `select_one`, a repeat whose `end_repeat` has no name, `required` written three ways. Because of the row with no module it is not importable: it returns `module_missing` for row 5 and nothing else.
- `multilang-form.xlsx`: two questions in one module, with a second label and hint language (`Français (fr)`). It has no issue once `fr` is installed.

## The template, in two revisions

`workbooks/template-v1.xlsx` and `workbooks/template-v2.xlsx` are one template (`form_id` `synthetic_household_survey`) before and after a replacement. Versions `2026010101` and `2026020202`. Sheets `survey`, `choices`, `settings`.

The module key is the `module` column of the survey sheet, the convention of the workbooks in `tests/assets`. The target design requires a key on every row but does not name the column. Every row has one, closing rows (`end_group`, `end_repeat`) included.

Languages: `English (en)`, `French (fr)` and the regional `French - Senegal (fr-SN)`. Default language `English (en)`.

| Sheet | Columns |
| --- | --- |
| `survey` | `module`, `type`, `name`, `label::<language>` ×3, `hint::<language>` ×3, `required`, `relevant`, `appearance`, `calculation`, `constraint`, `constraint_message::<language>` ×3, `choice_filter`, `repeat_count`, `default`, `media::image::<language>` ×3, `parameters`, `bind::odk:length` |
| `choices` | `list_name`, `name`, `label::<language>` ×3, `region` |
| `settings` | `form_title`, `form_id`, `version`, `default_language`, `instance_name`, `allow_choice_duplicates` (`yes`) |

What revision 1 contains:

| Need | Where |
| --- | --- |
| Modules | `household`, `crops`, `livelihoods`, `closing`, in that order |
| Multilingual text | Labels in all three languages on every labelled row and every choice. Hints on `respondent_name`, `hh_size` (blank in `fr-SN`) and `income`. Constraint messages on `hh_size`, `n_children`, `area`. `media::image` on `livelihoods_note`. The `fr-SN` text differs from `fr` on some rows |
| Cascading select | `district` filtered by `region=${region}`. The choice `district/central` exists twice, once per region. ODK Central refuses that with 400.15 unless the settings sheet has `allow_choice_duplicates`, which is why it does (recorded in C5) |
| CSV attachment | `village` is `select_one_from_file villages.csv`, filtered by district. The file is `workbooks/attachments/villages.csv` |
| Entity list reference | `farm` is `select_one_from_file farms.csv`. There is no `farms.csv`: it stands for the entity list `farms` |
| Image attachment | `livelihoods_note` shows `logo.png` (`workbooks/attachments/logo.png`, one pixel). `photo` is an `image` question with `parameters` |
| Group | `hh_group` around the household questions |
| Nested repeats | `crop_rep` contains `plot_rep`. `asset_rep` is a flat repeat |
| Zero values | `default` 0 on `hh_size`, `area`, `plot_trees`, `asset_count` |
| A non-spec column | `bind::odk:length` on `respondent_name` |
| Expressions | `relevant`, `constraint`, `calculation` (`hh_label`), `instance_name` |
| Other types | `geopoint`, `select_multiple`, `decimal`, `calculate`, `note` |

What revision 2 changes, and nothing else:

| Change | Detail |
| --- | --- |
| A question is renamed | `n_children` becomes `n_under5`, same position and text |
| A repeat is removed | `asset_rep` with `asset_name` and `asset_count` leaves `livelihoods` |
| A choice is renamed | `income_src/wage` becomes `income_src/salary` |
| A choice is removed | `crop_use/feed` |
| A module is added | `assets` between `household` and `crops`: `owns_livestock` (`select_one yn`) and `livestock_count`. Adds the list `yn` with choices `1` and `0` |

## Malformed workbooks

Each is the same small valid workbook (module `people`; `full_name`, `age`, `consent`; list `yn`; one language, which is also the default language of the settings sheet) with one thing wrong. `tests/Unit/Imports/Workbook/WorkbookValidatorTest.php` holds each to exactly the one issue code in the last column. Sheets `survey` (`module`, `type`, `name`, `label::English (en)`, `required`), `choices` (`list_name`, `name`, `label::English (en)`), `settings`.

| File | What is wrong | Issue |
| --- | --- | --- |
| `workbooks/malformed/duplicate-question-names.xlsx` | Two questions named `age`, in different modules. The second is the last row, so the rows of `people` stay together | `duplicate_question_name` |
| `workbooks/malformed/unbalanced-group.xlsx` | A `begin_group` that is never closed | `unclosed_begin` |
| `workbooks/malformed/unbalanced-repeat.xlsx` | An `end_repeat` with nothing open | `unbalanced_end` |
| `workbooks/malformed/missing-choice-list.xlsx` | `select_one colours`, and no list `colours` | `choice_list_missing` |
| `workbooks/malformed/duplicate-choices.xlsx` | Choice `1` twice in list `yn` | `duplicate_choice` |
| `workbooks/malformed/or-other.xlsx` | `select_one yn or_other` | `or_other_unsupported` |
| `workbooks/malformed/unknown-language.xlsx` | Labels under `label::Zzzish (zz-ZZ)`, in both sheets. `default_language` is `Zzzish (zz-ZZ)` too | `language_unknown` |
| `workbooks/malformed/missing-module-key.xlsx` | One row with an empty `module` cell and one with only spaces | `module_missing` |
| `workbooks/warnings/unused-choice-list.xlsx` | Valid, with a list `colours` no question uses. A warning, not an error | `unused_choice_list` |

## Central response shapes

`central/*.json` holds the key structure of ODK Central's answers, with synthetic values. Each file has `source`, `request` and `body`. `source` says where the shape comes from: recorded from ODK Central v2026.3.1 during the round-two review (2026-12-01), recorded from the same version by the real-Central suite of the reference app in C5 and C6 (2026-12-22, `apps/reference/tests/Central`), or written from the API reference and not yet recorded. `tests/Unit/Support/FakeOdkCentralShapeTest.php` holds `tests/Support/FakeOdkCentral.php` to these shapes key for key.

A recorded file is never the raw answer. Every token, session and `csrf` value is replaced (sixty-four zeros for an app user's), and so is every id, name, `acteeId`, marker, digest and time that belongs to the installation it was recorded on; no host name, e-mail address or person's name is kept. The suite writes cleaned answers to a directory outside the repository when `ODK_E2E_RECORD_DIR` is set (see its README); a fixture is written from those by hand.

| File | Source |
| --- | --- |
| `problem-401.2.json`, `problem-404.1.json` | Recorded in round two, and again with their messages in C5 |
| `submissions-list.json`, `submission-attachments.json` | Recorded |
| `odata-submissions-ids.json`, `odata-submissions-expanded.json` | Recorded. The `$skiptoken` inside the next link is opaque |
| `problem-409.6.json` | Code recorded; message and details documented |
| `session.json` | Recorded (C5) |
| `success.json` | Recorded (C5, and in C6 for a replaced draft, a draft made from the published version, a publication and the deletion of a form) |
| `project.json`, `project-read.json`, `projects-list.json` | Recorded (C5). One project in three shapes: the answer to its creation carries `acteeId`, a read carries neither that nor `verbs`, the list carries `verbs`. `archived` is null until a project is archived, and the description sent with a new project is kept |
| `app-user.json`, `app-users-list.json` | Recorded (C5). The answer to the creation carries `csrf` and `expiresAt` as well as the token; the list has the token only, and keeps an app user whose access was revoked with a null token. Every secret is sixty-four zeros, never a real one |
| `form-assignments.json`, `form-assignments-by-role.json` | Recorded (C5). The role's id differs per install, so the id in the file is synthetic; an actor is listed without its token |
| `form-draft.json` | Recorded (C5). A form that has only a draft answers `GET …/forms/{id}` with the same body. Recorded again in C6: the draft ODK Central makes from the published version has this shape and a new draft token, and a draft that replaces another keeps its token |
| `form.json` | Recorded (C6). A published form; its `draftToken` is null also while it has a draft. Each entry of `GET …/versions` has this shape, and only the live one has an `enketoId` |
| `form-fields.json` | Recorded (C6), with `?odata=false`. `binary` and `selectMultiple` are true or null |
| `form-draft-attachments.json` | Recorded (C6). `hash` is the MD5 of the file. An attachment without a file has neither `updatedAt` nor `size`, so the shape test holds each entry to its own. An upload is answered with the one attachment. The body of an attachment linked to an entity list is documented only |
| `problem-409.3.json`, `problem-403.1.json` | Recorded (C5). `details.table` names the table that refused the row; a repeated assignment has the fields `actorId`, `roleId`, `acteeId` |
| `problem-400.15.json`, `problem-400.16.json` | Recorded (C5; 400.16 again in C6 on a draft upload). The fake does not convert workbooks: a test injects the body with `failNext(details: …)`, `warnOnUpload()` or `rejectUpload()`, and `Unit/Central/CentralWorkbookCheckerTest` reads the fixture for it. `workflowWarnings` did not occur and is still documented only |
| `entity-list.json`, `entity.json`, `odata-entities.json` | Documented |

C6 (deploy and publish) was run against ODK Central v2026.3.1 on 2026-12-22 and recorded `form.json`, `form-fields.json` and `form-draft-attachments.json`, with a case each in `FakeOdkCentralShapeTest`. The answers to `POST …/draft` with no body and to `POST …/draft/publish` are `success.json`. Two behaviours the deploy relies on are now recorded: `POST …/draft` with no body copies the published version with its attachments and gives a new draft token, and an attachment's `hash` is the MD5 of its bytes. Not recorded, because the run could not produce them: a 409.6's message, a 400.15 on a team's form, and an attachment linked to an entity list.
