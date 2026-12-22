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
| `settings` | `form_title`, `form_id`, `version`, `default_language`, `instance_name` |

What revision 1 contains:

| Need | Where |
| --- | --- |
| Modules | `household`, `crops`, `livelihoods`, `closing`, in that order |
| Multilingual text | Labels in all three languages on every labelled row and every choice. Hints on `respondent_name`, `hh_size` (blank in `fr-SN`) and `income`. Constraint messages on `hh_size`, `n_children`, `area`. `media::image` on `livelihoods_note`. The `fr-SN` text differs from `fr` on some rows |
| Cascading select | `district` filtered by `region=${region}`. The choice `district/central` exists twice, once per region |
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

`central/*.json` holds the key structure of ODK Central's answers, with synthetic values. Each file has `source`, `request` and `body`. `source` says whether the shape was recorded from ODK Central v2026.3.1 during the round-two review or written from the API reference and not yet recorded. `tests/Unit/Support/FakeOdkCentralShapeTest.php` holds `tests/Support/FakeOdkCentral.php` to these shapes key for key.

| File | Source |
| --- | --- |
| `problem-401.2.json`, `problem-404.1.json` | Recorded |
| `submissions-list.json`, `submission-attachments.json` | Recorded |
| `odata-submissions-ids.json`, `odata-submissions-expanded.json` | Recorded. The `$skiptoken` inside the next link is opaque |
| `problem-409.6.json` | Code recorded; message and details documented |
| `session.json`, `success.json`, `project.json`, `app-user.json`, `form-assignments.json` | Documented |
| `form.json`, `form-draft.json`, `form-fields.json`, `form-draft-attachments.json` | Documented |
| `entity-list.json`, `entity.json`, `odata-entities.json` | Documented |
| `projects-list.json`, `form-assignments-by-role.json`, `problem-409.3.json` | Documented, not yet recorded (C5). The fake answers in these shapes |
| `app-users-list.json`, `problem-403.1.json` | Documented, not yet recorded (C5b). The list carries a token: the value is sixty-four zeros, never a real one. The status and code of the 403 for a revoked app user's key were recorded in round two; its message was not |
| `problem-400.15.json`, `problem-400.16.json` | Documented, not yet recorded (C5). The fake does not convert workbooks: a test injects the body with `failNext(details: …)`, and `Unit/Central/CentralWorkbookCheckerTest` reads the fixture for it |
