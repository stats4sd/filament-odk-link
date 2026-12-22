# Part C, milestone C3: implementation design

**Status**: Completed

Change log: [2026-12-21-part-c-c3-template-import.md](../change-logs/2026-12-21-part-c-c3-template-import.md).

Implementation design for [C3 of the Part C plan](2026-12-01-part-c-redesign.md#c3-import-revisions-and-distribution). It turns [section 4 of the target design](2026-11-27-target-design.md#4-template-import-and-distribution) into classes, signatures, write order and tests, on the schema and services built by [C2](2026-12-21-part-c-c2-implementation.md). Acceptance is in the [requirements ledger](2026-11-27-hotfix-requirements-ledger.md) (L12–L20, L22, L26, L27, L55, L56, L63, L65, L85). The findings it closes are in the [round-two review](../code-reviews/2026-12-01-package-review-round-2.md) (F1–F4, F6, F11, F14–F17, F21, F26, F28, F32, F34, F37, U1–U4, U27–U30).

Out of scope: owner adaptation and form resolution (C4), the real Central client (C5), build and deploy (C6), any Filament UI (step 7a). Each seam they use is named where it appears and collected in [section 13](#13-open-questions-and-risks).

**No migration is needed.** Every rule of section 4 fits the built schema. The places where the schema leaves a rule to convention instead of a column are listed in [section 13](#schema-fit).

**Decisions on 2026-12-21.** These override the text below wherever they differ.

- **Renames (question 1)**: report only. The import reports `possible_rename`, retires the old item with its owner content, and the limitation is documented. No resolving action.
- **Central check until C5 (question 4)**: always skip. There is no `import.central_check` config key, no `ODK_LINK_CENTRAL_CHECK` variable and no `HostConfiguration` check for it. The `WorkbookChecker` contract and its unavailable default stay; when the checker is unavailable the import proceeds and records the warning that the workbook was not checked by Central. C5 binds the real checker, and from then an unavailable Central is a failure.
- **Success notification (question 6)**: one non-persistent notification to the requester, or to the administrators when there is none.
- **Folders (question 14)**: `src/Jobs` and `src/Central` are approved.
- **Legacy tests**: deleting `SheetWiringTest`, `XlsImportTest` and the `validateTypeOrOther` test with the four legacy classes is approved, once each case has a named replacement.

**As built in C3a.** Where the code differs from sections 2, 3 and 11:

- Issue codes are the `IssueCode` enum, which carries severity and source; `WorkbookIssue::$code` stays a string.
- The reader uses `listWorksheetInfo()` for the row count before loading, checks the zip signature, caps each zip member at 16 MiB and does not load the `entities` sheet. `file_unreadable` carries no exception text.
- `WorkbookUpload::assertAcceptable()` and `checksum()` hold the upload refusals so the import action reuses them. The original file name is untrusted and must be sanitised before it names a stored file.
- Rows with a blank module, and choices with a blank list, are held under the key `''` so the validator can report them. The importer runs only on an error-free result and never sees them.
- A filter key that is too long is `value_too_long`, as the table in 3.1 says; the `filter_key_too_long` of 2.8 does not exist.
- `unused_choice_list` and `choice_list_missing` are suppressed when an earlier error would cascade into them.
- Fixtures: `unknown-language.xlsx` and `duplicate-question-names.xlsx` were regenerated to carry one fault each. `valid-form.xlsx` has a row without a module and reports `module_missing`.
- The 13 restored expectations were rewritten in place in their existing files, not moved.
- The architecture rule cannot name `Maatwebsite\Excel`, because Pest's loader fails on one of its classes. "No Laravel Excel in the workbook layer" is by convention.

**As built in C3b.** Where the code differs from sections 4 to 8 and 11:

- **A removed repeat's default table is deleted** with its shared variables when no other mapping, no record and no owner variable uses it. The design said the table is kept; kept, it would be an orphan `DeleteTemplate` cannot find. An override mapping is kept and reported (`mapping_path_absent`).
- `DeleteTemplate` removes only data tables mapped by this template alone and holding no record. An owner's variable in such a table is an `owner_content_exists` blocker.
- `FormModuleSynchroniser` is an interface bound to a no-op until C3c. `TemplateLock` is an injectable class. `WorkbookLoader` wraps read, parse and validate as a test seam.
- `variable_type_conflict` is raised only when another template mapping to the same table has a live question of that name with a different type; otherwise the type is updated.
- A retired base row that still names a list keeps the list.
- `revision_missing` also covers a stored file whose checksum is not the revision's.
- An identical upload takes a short path: lock, make current, complete unchanged. No parse and no Central call.
- A worker cannot be superseded at `complete()` once `write()` holds the row lock; the superseded case is proven at the checkpoint before the write.
- The Central test double is a scripted checker, not HTTP against the fake. `central_check_unavailable` exists as a code but nothing raises it until C5.
- Rename detection is a heuristic: same type or filter with the same default-language label, or the same slot among unchanged items.
- `DeletionScenarios::orphans()` is not extended; a test imports two revisions and a failing workbook, deletes the template and asserts every table count returns to its start.

**As built in C3c.** Where the code differs from sections 9 to 11:

- The real synchroniser is `DatabaseFormModuleSynchroniser` behind the `FormModuleSynchroniser` interface. `FormSyncResult` also lists the forms that gained a module.
- Forms are marked when the import changed anything, and also when a form gained a module without a content change. `forms_marked` counts newly marked forms. `SyncFormWithTemplate` marks the form when it gained a module.
- `DistributeTemplate` calls an internal `FormCreator`, not `CreateForm`, and reads owners in chunks. `receivesTemplate()` is called twice for an owner that gets a form.
- Availability is checked under the lock in the order privacy, inactive, withdrawn, not imported, not eligible.
- `SetModuleSettings` checks for replacements only on a change from replaceable to fixed. Making a module mandatory re-includes it in every form, inactive owners' included.
- `SetChoiceListSettings` does not refuse turning a permission off while owners have added or hidden choices.
- `OwnerCollisions` does not report the questions a replacement keeps from the module it replaces.
- The worker comparison runs one worker, wipes, then runs three deliveries, so table names match. The late worker waits on the operation row instead of exiting.
- Changed texts are written with one `CASE` statement per 500 rows.

Conventions used below:

- "Base content" means a template's own rows: `owner_id IS NULL` on the row and on every ancestor below the template (a template module, its template variant, that variant's rows, a template list, its template choices, template text on those rows and choices). A private template's base content has no owner on the children either; the template row carries it.
- "Owner content" is everything else under a template. The import never reads it as a candidate for update or removal.
- Action signatures follow the built convention, `handle(Actor $by, …)`, not the argument order of the design's prose.
- Namespaces are under `Stats4sd\OdkLink\Core`. New code goes in `Actions\`, `Imports\Workbook\`, `Imports\Template\`, `Events\`, `Listeners\`, `Exceptions\`, `Support\`, plus two new folders, `Jobs\` and `Central\` ([question 14](#13-open-questions-and-risks)).

## 1. Delivery

Three stacked PRs on `part-c/c3-template-import`. Each keeps the three suites green on MySQL, PHPStan clean with empty baselines, and the reference app bootable.

| PR | Contents | Acceptance check |
| --- | --- | --- |
| C3a · Workbook | `Imports\Workbook\*` (reader, value objects, parser, validator, issues), `Actions\InspectTemplateWorkbook`, `resources/lang/en/import.php`, config `import.max_file_kilobytes`, `import.max_rows`, the `WorkbookBuilder` and `WorkbookEditor` test supports, removal of `Imports\XlsImport`, `Imports\XlsformTemplate\XlsformTemplateValidator`, `Services\XlsformValidationHelper` and `Exceptions\XlsformValidationException` with their tests re-pointed. Also the carried-over queue item: the `queue.retry_after` check and the reference app default ([section 12](#queue-retry_after)) | Every malformed fixture returns exactly its code. `template-v1.xlsx` parses to the shape in `tests/fixtures/README.md`. `InspectTemplateWorkbook` issues one `SELECT` on `odk_languages` and no write. The 13 parser-level skipped expectations are restored |
| C3b · Import | `Actions\CreateTemplate`, `Actions\ImportTemplate`, `Jobs\ImportTemplateJob`, `Imports\Template\*` (plan, writer, sweep, default data structures, report), `Central\WorkbookChecker` with its result types and the `UnavailableWorkbookChecker` binding, `Support\TemplateLock`, events `TemplateImportCompleted` and `TemplateImportFailed`, the two listeners, failure codes and translations, config `import.central_check`, `import.max_stored_issues`, additions to `Deletion\TemplateContent` and `DeleteTemplate` | Same content imported twice keeps every id and writes no content row. Replacement v1 → v2 gives the documented result. An injected failure inside the transaction leaves every table as it was and the lock free. A concurrent start is refused. The remaining 9 skipped expectations are restored |
| C3c · Distribution | `Actions\SetModuleSettings`, `SetChoiceListSettings`, `DistributeTemplate`, `CreateForm`, `WithdrawTemplate`, `SyncFormWithTemplate`, `Imports\Template\FormModuleSynchroniser` wired into the import transaction, `Support\MarkFormsStale`, the performance test, the three-worker comparison, reference app feature tests, ledger and roadmap updates, the C3 change log | The v2 import inserts `assets` after `household` in every active form without moving a selection, and marks the forms. Inactive owners untouched. Performance thresholds of [section 10](#10-performance) met |

Differences from the starting suggestion, and why:

- **The Central workbook check interface moves from C3c to C3b.** The job calls it between validation and the transaction; shipping the job without the seam would mean rewriting its step order one PR later.
- **`CreateTemplate` is added (C3b).** `ImportTemplate(template, file, by)` takes a template and nothing in the design creates one. It also closes U28: the Central form id is generated, never the title.
- **Form sync is part of the import transaction but lands in C3c**, because no form can exist before `CreateForm` except through a factory. C3b's importer calls a `FormModuleSynchroniser` that C3b binds to a no-op and C3c replaces. The write order in [section 4.4](#44-write-order-inside-the-transaction) is the final one.

Each PR updates `RESTRUCTURING.md`, the [Part C plan](2026-12-01-part-c-redesign.md) status, `packages/odk-link-core/UPGRADING.md`, `packages/odk-link-core/CLAUDE.md` and `README.md`. One change log for C3, written with C3c, with a section per PR.

## 2. Workbook model

Namespace `Imports\Workbook`. Everything in this section is pure: no model, no query, no container. The one input that comes from the database, the set of installed language tags, is passed in.

### 2.1 Reading API

**Use PhpSpreadsheet's `Xlsx` reader directly. Do not use Laravel Excel's import concerns for this file.**

```php
$reader = IOFactory::createReader('Xlsx');   // PhpOffice\PhpSpreadsheet\IOFactory; never IOFactory::load(), which guesses the type
$reader->setReadDataOnly(true);              // values only: no styles, no number formats
$reader->setReadEmptyCells(false);           // a formatted but empty area costs nothing
$reader->setLoadSheetsOnly(['survey', 'choices', 'settings', 'entities']);
$workbook = $reader->load($path);
// per sheet: iterate $sheet->getRowIterator(), $row->getCellIterator() with setIterateOnlyExistingCells(true),
// and read each cell with $cell->getValue(). Never getCalculatedValue() or getFormattedValue().
$workbook->disconnectWorksheets();
```

Installed: `maatwebsite/excel` 4.0.8, `phpoffice/phpspreadsheet` 5.13.0 (transitive, [question 15](#13-open-questions-and-risks)).

| Requirement | Why this API | Finding |
| --- | --- | --- |
| Original header text | Laravel Excel's `WithHeadingRow` passes headings through `excel.imports.heading_row.formatter`, `slug` by default: `label::English (en)` and `bind::odk:length` are rewritten, and the only way to stop it is a process-wide static or the host's `config/excel.php`. Reading row 1 as cells keeps the text as typed. Keyed rows also drop a duplicated header silently; cells by column index do not | F11 (slugged `bind::` headers), U29 |
| Zero values | `getValue()` returns `0` as integer `0`, distinct from an absent cell. No truthiness test anywhere: blank is defined in 2.3 | F11 (`default` 0, `repeat_count` 0) |
| Expressions | XLSForm expressions are plain strings and arrive untouched. `required` holding an expression stays a string because nothing casts | F11 (`required` expression stored as 0) |
| Formula cells | `getValue()` returns the formula text (`=NOW()`, which all five workbooks in `tests/assets` have in `settings.version`). Nothing is calculated: no dependence on the calculation engine, no `NOW()` changing the checksum of the content | F11 |
| Sheet names | The reader exposes `$reader->listWorksheetNames($path)` before loading, so a missing or miscapitalised `survey` sheet is reported by name. `WithMultipleSheets` only returns the sheets asked for | U1 (no `survey` sheet was a 500) |
| Host independence | Laravel Excel applies the host's `excel.imports.read_only` and `ignore_empty`. The package must parse the same bytes the same way in every host | L63 |
| Cost | One pass, values only. The fake's `UploadedXlsform` already reads this way | F15 |

Laravel Excel stays the tool for exports (C7, C10). The `laravel-excel` skill's rule applies: package concerns first, PhpSpreadsheet where they do not cover the need; here they actively alter the input.

Only `.xlsx` is accepted ([question 16](#13-open-questions-and-risks)).

### 2.2 Sheets and columns

Sheet names are matched exactly and in lower case, as pyxform does.

| Sheet | Required | Use |
| --- | --- | --- |
| `survey` | Yes | Questions, modules, structure, text |
| `choices` | Only when a row names a list | Lists, choices, text |
| `settings` | No | One data row (row 2). Absent: stored settings are kept (L27) and a warning is raised |
| `entities` | No | Not imported in C3. Warning `sheet_ignored` ([question 9](#13-open-questions-and-risks)) |
| Any other | No | Ignored without an issue, as pyxform does |

Headers are row 1. A header is trimmed of outer whitespace and kept as typed; it is **matched** on its trimmed, lower-cased form (the real workbook `Test Mini HOLPA Fieldwork Survey.xlsx` has `Label::Espanol (es)`). A column whose header is blank is ignored; if it holds data, warning `column_without_header`. Trailing empty header cells (the asset workbooks have several hundred) cost nothing because empty cells are not read.

**Survey sheet**

| Header (matched form) | Goes to |
| --- | --- |
| `module` | The row's module key. Consumed, not stored on the row |
| `type` | `odk_survey_rows.type` as authored; parsed into base type, list name or file name (2.5) |
| `name` | `odk_survey_rows.name` |
| `relevant`, `constraint`, `calculation`, `required`, `read_only` (also `readonly`), `default`, `repeat_count`, `appearance`, `parameters`, `choice_filter`, `trigger` | The column of the same name, as a string or NULL |
| `label`, `hint`, `guidance_hint`, `constraint_message`, `required_message`, each alone or followed by `::<language>` | `odk_texts`, field of the same name |
| `image`, `audio`, `video`, `big-image`, each alone, with `media::` before it, and with `::<language>` after it | `odk_texts`, fields `image`, `audio`, `video`, `big_image`. The value is also an attachment reference (2.7) |
| `localisable_module` | Dropped. Warning `column_ignored` (L20, F32) |
| Anything else (`bind::odk:length`, `body::accuracyThreshold`, `instance::…`) | `odk_survey_rows.extra`, one `{"header": <as typed>, "value": <string>}` per non-blank cell, in workbook column order |

**Choices sheet**

| Header (matched form) | Goes to |
| --- | --- |
| `list_name` (also `list name`) | The list |
| `name` | `odk_choices.name` |
| `label`, media headers as above | `odk_texts` on the choice |
| `localisable` | Dropped. Warning `column_ignored` ([question 10](#13-open-questions-and-risks)) |
| Anything else (`region`, `filter2`, `geometry`) | `odk_choices.extra` as `{"header", "value"}` pairs. `odk_choice_lists.extra_fields` is the ordered list of such headers that have a value on at least one choice of that list |

**Settings sheet**: every non-blank cell of row 2 becomes a pair. Known keys (`form_title`, `form_id`, `version`, `default_language`, `instance_name`, `style`, `public_key`, `submission_url`, `allow_choice_duplicates`, `name`) are stored under their lower-case name, any other under its header as typed. Column order is irrelevant.

Fixtures, as read from the files (they are the test inputs):

| File | `survey` | `choices` | `settings` |
| --- | --- | --- | --- |
| `workbooks/template-v1.xlsx` | 28 rows, 25 columns: `module`, `type`, `name`, `label::` ×3, `hint::` ×3, `required`, `relevant`, `appearance`, `calculation`, `constraint`, `constraint_message::` ×3, `choice_filter`, `repeat_count`, `default`, `media::image::` ×3, `parameters`, `bind::odk:length`. Languages `English (en)`, `French (fr)`, `French - Senegal (fr-SN)`. Numeric cells: `default` 0 (four rows), `bind::odk:length` 80 | 15 rows: `list_name`, `name`, `label::` ×3, `region`. `district/central` twice, `region` `north` and `south` | `form_title`, `form_id`, `version` (numeric 2026010101), `default_language` `English (en)`, `instance_name` |
| `workbooks/template-v2.xlsx` | 26 rows, same columns | 16 rows, same columns | `version` 2026020202 |
| `workbooks/malformed/*.xlsx`, `workbooks/warnings/unused-choice-list.xlsx` | 2–4 rows: `module`, `type`, `name`, `label::English (en)`, `required` (`label::Zzzish (zz-ZZ)` in `unknown-language.xlsx`) | 2–4 rows: `list_name`, `name`, `label::English (en)`. Choice names are the numeric cells `1` and `0` | `form_title`, `form_id`, `version`, `default_language` |
| `valid-form.xlsx`, `multilang-form.xlsx` | 7 and 2 rows; `multilang` has `label::Français (fr)` | 2 rows | As above |
| `tests/assets/*.xlsx` (real-shaped) | Hundreds of empty header cells; `Label::Espanol (es)`; `media::image` with no language beside `label::English (en)`; two files with no `module` column | `localisable`, `filter2` | `version` is the formula `=NOW()` |

### 2.3 Cell values: zero and blank

One function, `CellValue::normalise(mixed $value): ?string`, is the only place a cell becomes a value.

| Cell holds | Result |
| --- | --- |
| Nothing, `''`, or only whitespace (including U+00A0) | `null` (blank) |
| A string | The string, outer whitespace trimmed, inner content untouched |
| An integer | Its decimal string: `0` → `'0'`, `2026010101` → `'2026010101'` |
| A float | Without a fractional part: the integer string (`80.0` → `'80'`). Otherwise PHP's shortest round-trip string (`0.5` → `'0.5'`) |
| A boolean | `'TRUE'` or `'FALSE'`, as pyxform reads it |
| A formula | Its text as authored, starting with `=`. Warning `formula_cell`, except for `settings.version` (the platform generates versions) |
| Rich text | `getPlainText()` |

Blank means "no value": the column is NULL, no `odk_texts` row is written, no `extra` pair is added. `'0'` is a value everywhere. A row is skipped when every cell other than `module` is blank. A choices row is skipped when every cell is blank.

### 2.4 Value objects

All `final readonly`, in `Imports\Workbook`.

```php
final readonly class WorkbookUpload            // what an action is given
{
    public function __construct(public string $path, public string $originalName) {}
    public static function fromUploadedFile(\Illuminate\Http\UploadedFile $file): self;
}

final class WorkbookReader
{
    /** Never throws for a bad file: an unreadable one is a RawWorkbook with a `file_unreadable` issue. */
    public function read(string $path): RawWorkbook;
}

final readonly class RawWorkbook  { /** @param list<string> $sheetNames  @param array<string, RawSheet> $sheets  @param list<WorkbookIssue> $issues */ }
final readonly class RawSheet     { /** @param list<RawHeader> $headers  @param list<RawRow> $rows */ public string $name; }
final readonly class RawHeader    { public int $column; public string $letter; public string $original; public string $matched; }
final readonly class RawRow       { public int $number; /** @var array<int, string> column index => normalised value, blank cells absent */ public array $cells; }

final class WorkbookParser
{
    /** @param list<string> $installedLanguageTags  Canonical tags from odk_languages. */
    public function parse(RawWorkbook $raw, array $installedLanguageTags): ParsedWorkbook;
}

final readonly class ParsedWorkbook
{
    public ParsedSettings $settings;
    /** @var list<WorkbookLanguage> In order of first appearance: survey columns, then choices columns. */
    public array $languages;
    /** @var list<ParsedModule> In order of first appearance in the survey sheet. */
    public array $modules;
    /** @var list<ParsedChoiceList> In order of first appearance in the choices sheet. */
    public array $choiceLists;
    /** @var list<ParsedAttachmentReference> */
    public array $attachments;
    /** @var list<ParsedRepeat> Outermost first. */
    public array $repeats;
    public IssueBag $issues;
}

final readonly class ParsedSettings
{
    public bool $sheetPresent;
    /** @var array<string, string> */
    public array $values;                 // every pair, keyed as in 2.2
    public ?string $defaultLanguageTag;   // resolved from `default_language`; null when blank or absent
    public ?string $instanceName;
}

final readonly class WorkbookLanguage     { public string $header; public string $tag; public string $name; }

final readonly class ParsedModule
{
    public string $key;
    public int $position;                 // 1-based
    /** @var list<ParsedSurveyRow> */
    public array $rows;
    public string $contentHash;           // 4.6
}

final readonly class ParsedSurveyRow
{
    public int $sheetRow;                 // row number in the workbook, for messages
    public string $name;                  // authored name, or `__end:{opener}` for a closing row
    public string $type;                  // as authored, trimmed
    public string $baseType;              // first word, normalised: `begin_group`, `select_one`, `select_one_from_file`, …
    public bool $isClosing;
    public int $position;                 // 1-based within the module
    public string $path;                  // enclosing groups and repeats: '' or '/hh_group', '/crop_rep/plot_rep'
    public ?string $listName;
    public ?string $attachmentName;
    /** @var array<string, ?string> The eleven expression columns by column name. */
    public array $columns;
    /** @var list<array{header: string, value: string}> */
    public array $extra;
    /** @var list<ParsedText> */
    public array $texts;
}

final readonly class ParsedText           { public TextField $field; public string $languageTag; public string $text; }

final readonly class ParsedChoiceList
{
    public string $listName;
    /** @var list<string> */ public array $extraFields;
    /** @var list<string> Subset of extraFields that are cascade filters (2.8). */ public array $filterFields;
    /** @var list<ParsedChoice> */ public array $choices;
    public bool $used;
}

final readonly class ParsedChoice
{
    public int $sheetRow;
    public string $name;
    public string $filterKey;             // '' when the list has no filter field or every filter cell is blank
    public int $position;                 // 1-based within the list, workbook order (L03)
    /** @var list<array{header: string, value: string}> */ public array $extra;
    /** @var list<ParsedText> */ public array $texts;
}

final readonly class ParsedAttachmentReference { public string $name; /** @var list<string> */ public array $referencedBy; public string $kind; }
final readonly class ParsedRepeat              { public string $path; public string $name; public string $moduleKey; public ?string $label; }
```

`ParsedRepeat::$path` is the repeat's own full path (`/crop_rep`, `/crop_rep/plot_rep`, `/hh_group/members`). It equals Central's field path and is the `path` of the repeat's data mapping.

### 2.5 Modules, structure and closing rows

- The `module` cell of every row that is not skipped is the module key: trimmed, case-sensitive, at most 100 characters. The workbook carries nothing else about a module.
- A module's rows must be contiguous. A module appearing in two separate runs is `module_not_contiguous` ([question 3](#13-open-questions-and-risks)).
- Each module must be structurally closed: a group or repeat opened in a module is closed in the same module (`structure_crosses_module`). This is what lets a module be left out or replaced on its own. All five module-keyed workbooks in `tests/assets` already meet both rules.
- Base types are the first word of `type`, lower-cased, with `begin group`, `end group`, `begin repeat`, `end repeat` normalised to the underscore form.
- `select_one X`, `select_multiple X` and `rank X` name a list. `select_one_from_file F` and `select_multiple_from_file F` name a file. `csv-external` and `xml-external` name the file `{name}.csv` or `{name}.xml`. A trailing `or_other` is refused.
- **Path.** Walking the sheet with a stack of open groups and repeats, a row's `path` is `'/' . implode('/', stack)` or `''` at the top. An opener's own path is its enclosing chain, without itself. Because modules are closed, the path within a module is the path within the form.
- **Closing rows.** `end_group` and `end_repeat` take the internal name `__end:{name of the opener they close}`, the opener's `path`, and their own position. `__end:` cannot collide with an authored name: a colon is refused in a name. Because question names are unique in the workbook, so are these. A name typed on a closing row is ignored, as pyxform does. A closing row has no text, and C7 leaves out every row whose name starts with `__end:` (`SurveyRow::isClosing()` is added for it). This replaces positional identities of every kind (F28).
- Names are unique across the whole workbook, case-sensitively, groups and repeats included (`duplicate_question_name`). A name matches `^[A-Za-z_][A-Za-z0-9_.-]*$`, at most 255 characters; a path is at most 500 (C2 design 2.6).

### 2.6 Languages

Header grammar: `<field>` or `<field>::<language>`, where `<field>` is a text field of 2.2 (optionally `media::<kind>`), and `<language>` is `<name> (<tag>)`, the tag being the text inside the last pair of parentheses.

| Case | Result |
| --- | --- |
| `label::French - Senegal (fr-SN)` | Tag `LanguageTag::canonical('fr-SN')`, name `French - Senegal`. Looked up in `odk_languages` by tag only. The name in the workbook is not stored: C6 writes `{name} ({tag})` from the language row |
| Tag not installed (`label::Zzzish (zz-ZZ)`) | Error `language_unknown`, once per language with every affected column (D11: reject unknown languages) |
| No parentheses or an invalid tag (`label::English`) | Error `language_header_malformed` |
| No language (`label`, `media::image`) | The column belongs to the default language of `settings.default_language`. With no default language set: error `language_unspecified` |
| Two columns resolving to one field and tag (`label::French (fr)` and `label::Français (fr)`, or `label` beside `label::English (en)` with English as default) | Error `duplicate_text_column` |
| `settings.default_language` names a language that no column uses, or is malformed | Error `default_language_unknown` |
| `fr` and `fr-SN` | Two languages (design 2: regional tags are distinct) |

`odk_templates.default_language_id` is the resolved default language, or NULL. A language has no row of its own per template: a template's languages are the distinct languages of its template text.

### 2.7 Attachment references

One `ParsedAttachmentReference` per distinct file name, from three places: a `*_from_file` type (`kind` `select_from_file`), `csv-external` and `xml-external` (`kind` `external`), and every non-blank media text cell of either sheet (`kind` `media`). `referencedBy` lists the question names (for a choice: `list_name/name`). The survey row's `attachment_name` is set for the first two kinds. In `template-v1.xlsx` this gives `villages.csv`, `farms.csv` and `logo.png`.

### 2.8 Cascade filter columns

`odk_choices.filter_key` exists so one name can sit under two parents. The design does not say how it is derived; this is the rule ([question 2](#13-open-questions-and-risks)).

- A list's **filter fields** are those of its `extraFields` whose header occurs as a whole word, not inside `${…}`, in the `choice_filter` of at least one survey row that uses the list. For `district`, `choice_filter` is `region=${region}`, so the filter field is `region`.
- A choice's `filterKey` is the values of the filter fields in column order, joined with `|`, a blank cell contributing an empty string. A list with no filter field gives `''` for every choice. At most 255 characters (`filter_key_too_long`).
- `template-v1.xlsx`: `district/upper` → `north`, `district/central` → `north` and `south` (two choices), `district/lower` → `south`, every other choice `''`.
- A repeated `(list, name, filterKey)` is `duplicate_choice`. In `duplicate-choices.xlsx` the list has no filter field, so `yn/1` twice is an error.
- The filter columns stay in `extra` as well: the key identifies, `extra` reproduces the workbook.

## 3. Validation

All issues are collected before anything is reported. A run never stops at the first one.

```php
enum IssueSeverity: string { case Error = 'error'; case Warning = 'warning'; }
enum IssueSource: string   { case Local = 'local'; case Central = 'central'; }

final readonly class WorkbookIssue
{
    /** @param array<string, scalar|list<scalar>|null> $params */
    public function __construct(
        public string $code,
        public IssueSeverity $severity,
        public IssueSource $source = IssueSource::Local,
        public ?string $sheet = null,
        public ?int $row = null,           // first affected workbook row
        public ?string $column = null,     // header as typed
        public array $params = [],
    ) {}

    public function message(): string;     // __("odk-link::import.issues.{$code}", $params); falls back to `unknown`
    /** @return array{code: string, severity: string, source: string, sheet: ?string, row: ?int, column: ?string, params: array<string, mixed>} */
    public function toArray(): array;
    public static function fromArray(array $issue): self;
}

final class IssueBag   // add(), merge(), errors(), warnings(), hasErrors(), all(): list<WorkbookIssue> in sheet, row, code order
```

Message key is always `odk-link::import.issues.{code}`. One issue per subject, with every affected row in `rows`, so a workbook with 40 blank module cells is one line (L65).

### 3.1 Local issues

Detected by: **R** reader, **P** parser, **V** `WorkbookValidator::validate(ParsedWorkbook): IssueBag`, **A** the import plan, which needs the database and so runs only in the job.

| Code | Severity | Params | By | Answers |
| --- | --- | --- | --- | --- |
| `file_unreadable` | Error | — | R | U1 |
| `too_many_rows` | Error | `sheet`, `limit` | R | |
| `sheet_missing` | Error | `sheet`, `found` (a sheet whose name differs only by case or spaces, else null) | R | U1 |
| `sheet_empty` | Error | `sheet` | R | U1 |
| `sheet_ignored` | Warning | `sheet` | R | |
| `settings_sheet_missing` | Warning | — | P | L27 |
| `column_missing` | Error | `sheet`, `column` (`type`, `name`, `module`; `list_name`, `name`) | P | U29 |
| `column_duplicate` | Error | `sheet`, `column`, `columns` (letters) | P | F11 |
| `column_without_header` | Warning | `sheet`, `columns` | P | |
| `column_ignored` | Warning | `sheet`, `column` | P | L20, F32 |
| `formula_cell` | Warning | `sheet`, `cells` | P | F11 |
| `language_unknown` | Error | `language`, `tag`, `columns` | P | U29, D11 |
| `language_header_malformed` | Error | `column` | P | U29 |
| `language_unspecified` | Error | `columns` | P | |
| `duplicate_text_column` | Error | `field`, `tag`, `columns` | P | |
| `default_language_unknown` | Error | `value` | P | L27 |
| `module_missing` | Error | `rows` | V | L65, F28, U29 |
| `module_not_contiguous` | Error | `module`, `rows` | V | F28 |
| `structure_crosses_module` | Error | `name`, `rows` | V | |
| `unclosed_begin` | Error | `name`, `type` | V | |
| `unbalanced_end` | Error | `type` | V | |
| `mismatched_end` | Error | `expected`, `found`, `name` | V | |
| `type_missing` | Error | `rows` | V | |
| `name_missing` | Error | `rows` | V | F28 |
| `name_invalid` | Error | `name` | V | F11 (names are never rewritten) |
| `value_too_long` | Error | `what` (`name`, `path`, `module`, `list_name`, `choice`, `filter_key`), `value`, `limit` | V | |
| `duplicate_question_name` | Error | `name`, `rows` | V | |
| `or_other_unsupported` | Error | `name` | V | |
| `select_without_list` | Error | `name` | V | |
| `choice_list_missing` | Error | `name`, `list` | V | |
| `file_name_missing` | Error | `name` | V | |
| `choice_list_name_missing` | Error | `rows` | V | |
| `choice_name_missing` | Error | `list`, `rows` | V | |
| `duplicate_choice` | Error | `list`, `name`, `filter`, `rows` | V | |
| `unused_choice_list` | Warning | `list`, `rows` | V | F37 |
| `label_missing` | Warning | `name` (a question with no label and no hint in any language; structure, `calculate`, `hidden` and metadata types exempt) | V | U29 |
| `choice_label_missing` | Warning | `list`, `name` | V | U29 |
| `label_missing_in_language` | Warning | `tag`, `count`, `names` (first 20) | V | |
| `variable_type_conflict` | Error | `name`, `table`, `existing`, `incoming` | A | Design 5.5: never silently combine |
| `attachment_unlinked` | Warning | `name`, `referenced_by` | A | L56, F26a |
| `attachment_unreferenced` | Warning | `name` | A | F26d |
| `possible_rename` | Warning | `kind` (`question`, `choice`), `from`, `to`, `in`, `owner_content` (bool) | A | L26 |
| `owner_collision` | Warning | `kind` (`choice`, `choice_list`, `question`, `module`), `name`, `in`, `owners` (ids) | A | Design 4.5, D7 |
| `content_retained` | Warning | `kind`, `name`, `in`, `owners` | A | L12 |
| `source_text_removed` | Warning | `kind`, `name`, `field`, `tag`, `owners` | A | L19 |
| `mapping_path_absent` | Warning | `path`, `table` | A | L85 |

Labels are warnings locally, on purpose. Central refuses a question blank in every language (400.15) and D10 refuses a missing required label at build time; C3 reports early without duplicating either rule.

### 3.2 Central issues

Kept distinct by `source = central`. Central's text is free text from pyxform, so it travels as a parameter and is escaped on display.

| Code | Severity | Params | When |
| --- | --- | --- | --- |
| `central_error` | Error | `message` (redacted), `code` (`400.15`) | The check rejected the workbook |
| `central_warning` | Warning | `message` (redacted), `code` (`400.16`) | The check accepted it with warnings |
| ~~`central_check_skipped`~~ | — | — | Removed in C5a: a check that did not run fails the import with `central_check_unavailable` ([C5 design, section 4.2](2026-12-22-part-c-c5-implementation.md#42-importtemplatejob)) |

The Central check runs only on a workbook with no local error (U27: nothing reaches Central from a workbook the platform has already refused), so a run never mixes local errors with Central errors, and an admin never sees "ODK returned the following error" for something ODK did not say (U3, F26).

### 3.3 Where issues are stored and returned

| Place | Holds |
| --- | --- |
| `InspectTemplateWorkbook` | Returns `WorkbookInspection`. Stores nothing |
| `odk_operations.context.issues` | Every issue of the run as `toArray()`, local and Central, errors and warnings, at most `import.max_stored_issues` (500). `context.issues_omitted` counts the rest. Written by `checkpoint()` |
| `odk_operations.counts` | `errors`, `warnings`, and after a success the content counters of [section 7.4](#74-counts-and-report) |
| `odk_operations.errors` | The one failure entry (`workbook_invalid`, …) written by `fail()`, as in C2 |
| `odk_template_revisions` | Nothing but `imported_at`. A revision's outcome is its operation's, found through `context.revision_id` |

```php
namespace Stats4sd\OdkLink\Core\Actions;

class InspectTemplateWorkbook
{
    /**
     * Local checks only: no call to ODK Central, no write. With a template, also asked about that template.
     *
     * @throws AccessDenied|OwnerMismatch|OwnerInactive|InvalidWorkbookUpload|MissingPrecondition
     */
    public function handle(Actor $by, WorkbookUpload $file, ?Template $template = null, (Model&FormOwner)|null $owner = null): WorkbookInspection;
}

final readonly class WorkbookInspection
{
    public bool $importable;                 // no error
    /** @var list<WorkbookIssue> */ public array $issues;
    public string $checksum;                 // SHA-256 of the bytes
    /** @var array{modules: list<string>, languages: list<string>, questions: int, choice_lists: int, choices: int, repeats: list<string>, attachments: list<string>, default_language: ?string} */
    public array $summary;
}
```

Authorised as `templates.manage`, `Change`, on the template when given, else at the named owner's or platform scope. `InvalidWorkbookUpload` (new, in `Exceptions\`) is thrown before any parsing for a missing file, a name not ending `.xlsx`, a file larger than `import.max_file_kilobytes` or an empty file; its `reason()` is `missing`, `not_xlsx`, `too_large` or `empty` and its message is `odk-link::import.upload.{reason}`. `MissingPrecondition` with `HostEnvironment::noLanguages()` when `odk_languages` is empty. Nothing in this path can produce a 500 from a bad file (U1, U2).

## 4. Stable identity and upsert

Namespace `Imports\Template`. `TemplateImporter::apply()` is called by the job inside `Operations::write()`.

```php
final class TemplateImporter
{
    /** @throws ImportRefused  carrying the issues, when the plan finds an error; the transaction rolls back */
    public function apply(Template $template, TemplateRevision $revision, ParsedWorkbook $workbook): TemplateImportReport;
}
```

Collaborators, each replaceable in the container so a test can make one throw: `ExistingTemplateContent` (loads), `ImportPlan` (pure diff), `TemplateContentWriter`, `TemplateSweeper`, `DefaultDataStructures`, `FormModuleSynchroniser`, `Support\MarkFormsStale`.

### 4.1 Natural keys

| Table (base content only) | A row is matched on | Updated when different | Never touched by an import |
| --- | --- | --- | --- |
| `odk_templates` | The template | `settings`, `default_language_id` (both only when the workbook has a settings sheet, L27), `current_revision_id` | `title`, `owner_id`, `central_form_id`, `withdrawn_at` |
| `odk_modules` | `(template_id, owner_key = 0, key)` | `position`, `retired_at` → NULL | `label`, `is_optional`, `is_replaceable` (L20, F32) |
| `odk_module_variants` | `(module_id, owner_key = 0)` | `content_hash` | `managed_by` (NULL), `base_content_hash` (NULL) |
| `odk_survey_rows` | `name` among **all** template variants of the template, retired rows included | `module_variant_id` (a question moved to another module keeps its id), `type`, `position`, `path`, `choice_list_id`, `attachment_name`, the eleven expression columns, `extra`, `retired_at` → NULL | — |
| `odk_choice_lists` | `(template_id, owner_key = 0, list_name)` | `extra_fields`, `retired_at` → NULL | `owners_may_add`, `owners_may_hide` (A2) |
| `odk_choices` | `(choice_list_id, owner_key = 0, name, filter_key)`; then the single-candidate rule below | `position`, `extra`, `filter_key`, `retired_at` → NULL | — |
| `odk_texts` | `(item_type, item_id, field, language_id, owner_key = 0)` | `text` | `source_hash` (NULL on template text) |
| `odk_template_attachments` | `(template_id, name)` | Nothing | `source`, `choice_list_id`, `entity_list_name`, the stored file |
| `odk_data_mappings` | `(template_id, owner_key = 0, path)` | Nothing | `data_table_id`, `is_override` (L85) |
| `odk_data_tables` | Through the mapping; a new one by generated name (4.5) | Nothing | `label`, `key_variable` |
| `odk_variables` | `(data_table_id, owner_key = 0, name)` | `label`, `type`, `position`, `choice_list_id`, `retired_at` → NULL | — |

New rows: a module starts with `is_optional = 0`, `is_replaceable = 0` (A1) and `label` set to its key ([question 5](#13-open-questions-and-risks)); a list starts with both permissions off (A2); an attachment definition starts as `source = file` with no stored file, which is the "unlinked" state ([schema fit](#schema-fit)).

**Single-candidate rule for choices.** After exact matching, within one list, if exactly one existing template choice and exactly one incoming choice of the same `name` are left unmatched, they are the same choice and `filter_key` is updated in place. This covers a choice moved to another parent and a list that gains or loses its filter. With more than one candidate on either side nothing is matched: the old ones go to the sweep and the new ones are inserted.

**A row is written only when it differs.** The plan compares every existing row with the incoming one in PHP and emits inserts, updates and removals. A column is compared as stored (`'0'` differs from NULL; `extra` is compared as decoded arrays, since MySQL reorders nothing inside an array of pairs). An unchanged row keeps its `updated_at`.

### 4.2 Proof of stable ids

`Imports/Template/RepeatImportTest`: import `template-v1.xlsx`; record `id` and `updated_at` of every row of the eleven tables above; re-save the workbook with `WorkbookEditor` (same cells, different bytes, so a different checksum and the full path, not the identical-upload shortcut); import again after travelling one hour. Every id set is equal, no `updated_at` moved on any content table, `odk_operations.counts` shows zero created, updated, removed and retired, no form is marked, and the only writes are the revision, the pointer and the operation. Run with a team's hidden choice, owner text on a filtered and an unfiltered choice and on a survey row: all still attached (F1, L16).

### 4.3 Text

- Template text is written once per item, field and language: one `odk_texts` row, whichever modules use the list (L18, F4). A list exists once per template, so there is no second copy to fall behind.
- Existing template text of the template's rows and choices is loaded in one query, keyed `item_type:item_id:field:language_id`. New text is bulk-inserted in chunks of 1,000; changed text is updated by id; template text whose cell is now blank, or whose language column is gone, is deleted by id.
- Text is never written with an owner, and never to an owner's choice or row: the writer's item ids come only from base content (L18).
- When template text is removed from an item that survives and an owner has text for the same item and field, `source_text_removed` names the item and the owners (L19). The owner's text stays. Staleness of owner text is C4's `source_hash` comparison; C3 stores no flag.
- A blank template cell is no row. An empty string is reserved for an owner's explicit blank.

### 4.4 Write order inside the transaction

One transaction, opened by `Operations::write($handle, …)`, which has already locked the operation row.

| # | Step | Tables written |
| --- | --- | --- |
| 1 | `TemplateLock::exclusive($template)`: `SELECT id FROM odk_templates WHERE id = ? FOR UPDATE`. Serialises with `DeleteTemplate`, `CreateForm`, `SetModuleSettings` and, from C4, every owner mutation under the template | — |
| 2 | Load existing base content, owner dependants and forms: about ten `SELECT`s, no locking reads | — |
| 3 | Build the `ImportPlan`. An error here (`variable_type_conflict`) throws `ImportRefused` | — |
| 4 | Template `settings`, `default_language_id` | `odk_templates` |
| 5 | Choice lists: insert new, update changed, un-retire | `odk_choice_lists` |
| 6 | Choices: insert new (bulk), update changed | `odk_choices` |
| 7 | Modules: insert new, update position, un-retire | `odk_modules` |
| 8 | Template variants for new modules | `odk_module_variants` |
| 9 | Survey rows: move, update, insert new (bulk, 500 per statement), then read back the new ids by `(module_variant_id, name)` | `odk_survey_rows` |
| 10 | Text: delete removed, update changed, insert new (bulk) | `odk_texts` |
| 11 | Attachment definitions for new references | `odk_template_attachments` |
| 12 | Sweep ([section 5](#5-sweep)) | `odk_texts`, `odk_survey_rows`, `odk_choices`, `odk_choice_lists`, `odk_modules`, `odk_module_variants`, `odk_template_attachments` |
| 13 | Variant `content_hash` for every module whose hash changed | `odk_module_variants` |
| 14 | Default data structures (4.5) | `odk_data_tables`, `odk_data_mappings`, `odk_variables` |
| 15 | Sync forms and mark them when the import changed anything ([section 9.5](#95-syncformwithtemplate)) | `odk_form_modules`, `odk_forms` |
| 16 | `imported_at = now` on the revision (`forceFill`), `current_revision_id` on the template | `odk_template_revisions`, `odk_templates` |
| 17 | `checkpoint($handle, 'applied', context: ['issues' => …, 'report' => …])`, then `complete($handle, new TemplateImportCompleted(…), $counts)` | `odk_operations` |

Lists come before rows because a row references its list. Bulk inserts use the query builder with explicit timestamps and encoded JSON; no model event is relied on. Deletes in the sweep run children first.

### 4.5 Default data tables, mappings and variables

Created at import for the template's own structure (A8); owner additions are C6's.

- **Paths**: `''` for the root and each `ParsedRepeat::$path`.
- **Mapping**: for each path, an existing `(template, owner_key = 0, path)` row is left exactly as it is, override or not. A missing one is created with `is_override = 0` and a new table.
- **Table name**: the root is `settings.form_id` if the workbook has one, else the template's `central_form_id`; a repeat is `{root}_{repeat name}`. `odk_data_tables` is unique on `(owner_key, name)` across all templates, so if the name is taken a numeric suffix is added (`_2`, `_3`). Sharing a table between templates is never the result of a name coincidence; it takes `SetDataMapping` (C4). Label: the template title for the root, the repeat's default-language label or its name for a repeat. `owner_id` is the template's (a private template's tables are private).
- **Variables**: one per question that holds an answer, which excludes group and repeat openers, closing rows and `note` ([question 11](#13-open-questions-and-risks)). It goes to the table of the nearest enclosing repeat's mapping, else the root's. `name` is the question name, `type` the base type, `label` the default-language label, `choice_list_id` the list for a select or rank, `position` the order in the form.
- **Conflict**: when the target table already has a shared variable of that name with a different `type`, the import is refused with `variable_type_conflict`. It can only happen after an admin has pointed this template at an existing table.
- **Removed question**: its variable is retired (`retired_at`), never deleted (A9, D22), unless another template that maps a path to the same table still has a current question of that name. It is un-retired if the question returns.
- **Removed repeat**: its mapping is deleted when `is_override = 0`; an override is kept and reported as `mapping_path_absent`. The data table and its variables are kept: builds have frozen the mapping and records may exist.

### 4.6 Content hash

`ParsedModule::$contentHash` is the SHA-256 of the canonical JSON (`JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`) of the module's rows in position order, each as the ordered array `[name, type, path, listName, attachmentName, columns (fixed order), extra, texts sorted by field then tag]`. It is computed from the parsed workbook before anything is written, never from values read back (C2 design 2.1). It is stored on the template variant. C4 compares it with a replacement's `base_content_hash` (D5). Choices are not in it: a list is resolved per owner.

### 4.7 Rename ambiguity and collisions

**Renames are never guessed.** A workbook has no identifier other than names. A question or choice whose name changed is, to the import, one removal and one addition: the new one gets a new id, and the old one is removed or retired by the sweep. The import reports it:

- `possible_rename` when, in one module (or one list), a removed item and an added item have the same type (for a choice: the same `filter_key`) and the same default-language label, or occupy the same position among the unchanged items. `owner_content` says whether the old item had owner text or hides, which did not move.
- In `template-v2.xlsx` this reports `n_children` → `n_under5` in `household` and `income_src/wage` → `income_src/salary`.
- Moving owner content from the old item to the new one needs both ids, which is the "stable identity" of the design. C3 ships no action for it ([question 1](#13-open-questions-and-risks), a user decision). The limitation is documented in the README, which L26 allows.

**Collisions.** The unique keys include `owner_key`, so a template item and an owner's item of the same name can coexist. When an import adds or un-retires a template item that an owner already has, nothing is merged and `owner_collision` names the kind, the name and the owners:

| Kind | Collision |
| --- | --- |
| `choice` | A template choice and an owner choice with the same `(choice_list_id, name, filter_key)` |
| `choice_list` | A template list and an owner list with the same `(template_id, list_name)` |
| `question` | A template question and a question in an owner's variant (own module or replacement of another module) of the same template with the same `name` |
| `module` | A template module and an owner module with the same `(template_id, key)` |

**What "blocks a build" means in stored state.** There is no flag column and none is needed: a collision *is* the coexistence of the two rows. `Imports\Template\OwnerCollisions::of(Template $template, ?int $ownerId = null): list<OwnerCollision>` computes them with four queries and is the single definition. The import uses it for the report; C4's `ValidateFormDefinition` must call it for the form's owner and return each as a blocking problem, so C6 cannot build that owner's form until the owner renames or deletes its item, or the template changes. Other owners are unaffected. The same holds for a retired template item that an owner still depends on: C4 reads `retired_at` and reports it.

## 5. Sweep

`TemplateSweeper` runs at step 12, in the same transaction, after every upsert. Its candidates are selected by id from the base content loaded at step 2 that the plan did not match. **No query in it can select a row with an owner, a row under an owner's module, variant or list, or a row of another template** (L12, L13, F2, F3): every statement is `WHERE id IN (…)` over ids that came from `template_id = ?` and `owner_id IS NULL` at each level.

A "dependant" is owner content that refers to a base row.

| Table | Candidate | Removed | Retired (`retired_at = now`) | Otherwise |
| --- | --- | --- | --- | --- |
| `odk_texts` (template) | Text of a surviving item whose cell is blank or whose language is gone | Always | — | Owner text on the item stays; `source_text_removed` |
| `odk_survey_rows` | A template row whose name is not in the workbook | When no owner text refers to it. Its template text goes first | When an owner has text on it. Its template text is kept, so the owner's wording still has its source | — |
| `odk_choices` | A template choice not in the workbook | When no `odk_hidden_choices` row and no owner text refers to it. Its template text goes first | When an owner hides it or has text on it | A choice of a list that is itself retired: retired with the list, never removed |
| `odk_choice_lists` | A template list not in the workbook | When it has no dependant: no owner choice in it, no retained choice, no survey row of any owner variant with `choice_list_id` pointing at it, no attachment generated from it. Choices first | When it has one. All its template choices are retired with it and kept, so an owner's question that still uses the list still has choices | A list in the workbook that no question uses is **kept** and reported as `unused_choice_list` (F37) |
| `odk_modules` | A template module whose key is not in the workbook | When no `odk_form_modules` row and no owner variant refers to it and none of its rows was retained. Rows, template text and the template variant go first | In every other case. Its rows are swept by the row rule. Its settings and every form's selection of it are kept, so a module that comes back in a later revision returns as it was | — |
| `odk_module_variants` | The template variant of a removed module | With its module | — | A retired module keeps its template variant |
| `odk_template_attachments` | A definition no row or media cell refers to | When unlinked (source `file`, no stored file) | — | A linked one is kept and reported as `attachment_unreferenced`: a build resolves only referenced attachments, so it cannot block anything (F26d, L56) |
| `odk_data_mappings`, `odk_variables`, `odk_data_tables` | See 4.5 | Non-override mapping of a removed repeat | Variables | Tables never |
| Earlier retired rows, choices, lists and modules | Every base row with `retired_at` set and still absent | When its dependants are now gone | — | Stays retired |

`content_retained` lists everything retired in this run with the owners it was kept for.

**How owner content is protected, layer by layer.**

1. The sweep cannot name an owner row (above).
2. Rows covered by a foreign key (an owner choice in a template list, a hide of a template choice, an owner variant of a template module, an owner row using a template list, a form's module selection) are behind `RESTRICT`. A bug in the dependant check fails the statement and rolls the import back; it cannot delete or orphan owner content. `ON DELETE SET NULL` cannot occur on an owner key (MySQL allows only `RESTRICT` beside `owner_key`), so nothing is ever promoted to shared.
3. `odk_texts` is polymorphic and has no foreign key. Here the dependant check is the only protection, so `TemplateSweeper` deletes text **by id**, from the list of template text ids loaded at step 2, and never by `item_id`. An owner's text is therefore not removable even when its item is.
4. `odk_survey_rows.module_variant_id` cascades, but a template variant is only deleted with a module that has no retained row, and an owner variant has its own `RESTRICT` reference to the module.
5. **Concurrent owner mutations.** The exclusive template lock of step 1 only excludes writers that take the lock. `Support\TemplateLock::shared(Template)` (`SELECT … FOR SHARE` on the template row) is shipped in C3b, and **every C4 action that writes owner content under a template must call it first, inside its transaction.** Without it, an owner text inserted between step 2 and step 12 could be left pointing at a removed row. `tests/Architecture` gets a rule in C4; C3 states the contract and tests it with a second connection.

**`Deletion\TemplateContent` and `OwnerTemplateContent`.** C3 adds no table and no morph, so the existing lists stay complete, with one addition:

- `TemplateContent::exclusiveDataTables()`: the data tables every one of whose mappings belongs to this template and that hold no record, and `TemplateContent::exclusiveVariables()` under them. Before C3 nothing created a table with a template; now every import does, and `DeleteTemplate` would leave them behind.
- `Template::deletionImpact()` adds `->remove('data_tables', …)` and `->remove('variables', …)`. `DeleteTemplate` deletes the mappings, then those variables, then those tables. A table with records, or one another template also maps to, is kept.
- `DeletionScenarios::importedTemplate()` is rebuilt on a real import of `template-v1.xlsx`, and `DeletionScenarios::orphans()` gains a count of mapping-less, record-less, variable-bearing shared tables.
- `OwnerTemplateContent` needs nothing: `CreateForm` writes only `odk_forms` and `odk_form_modules`, both already listed. A form's rows for a retired module go with the form.

## 6. Revisions

- **Storage.** One `odk_template_revisions` row per upload, with the file in its `workbook` media collection (single file, private disk through `OdkLinkStorage::disk()`). A second upload is a second row with its own file, so it cannot remove the first one's file while that import runs (F34). The stored file name is `template-{template id}-r{number}.xlsx`; the name the user uploaded is `original_filename`. Download goes through the existing `DownloadFile` row for `TemplateRevision`.
- **Number.** `max(number) + 1` under the exclusive template lock, backed by the unique key.
- **States.** Derived, not stored (`TemplateRevision::state(): RevisionState`):

| State | Condition |
| --- | --- |
| `current` | `id = odk_templates.current_revision_id` |
| `imported` | `imported_at` set, not current (an earlier success) |
| `pending` | `imported_at` NULL and its operation is unfinished |
| `failed` | `imported_at` NULL and its operation failed |
| `abandoned` | `imported_at` NULL and no operation names it (the request died between storing the file and starting the run) |

- **Advancing.** `current_revision_id` is written at step 16 only, in the transaction that applies the content. It always names the revision whose content the tables hold.
- **Identical upload.** When the upload's checksum equals the current revision's, the job skips parsing, the Central check and the content steps. In one guarded transaction it sets `imported_at`, advances `current_revision_id` to the new revision and completes with `changed = false`. A revision and an operation are added; no content row, form or stale mark changes. An upload identical to a *failed* revision is imported in full.
- **Failure.** The revision row and its file stay, with `imported_at` NULL, so an admin can download what was refused. The operation holds why. `current_revision_id`, every content table, every form and all owner content are as they were, because every content write is in the one transaction (L55, U30). The last good revision's workbook is untouched and the next upload starts normally.
- **Deletion.** The C2 guard already refuses the current revision and one with builds. `DeleteTemplate` removes them all.

## 7. Operation flow

### 7.1 `CreateTemplate`

```php
class CreateTemplate
{
    /** @throws AccessDenied|OwnerInactive */
    public function handle(Actor $by, string $title, (Model&FormOwner)|null $owner = null): Template;
}
```

`templates.manage`, `Change`, at platform scope or the named owner's. Creates the row with `settings = {}`, no language, no revision, and `central_form_id = 'tpl_' . strtolower((string) Str::ulid())`. The title is free text, need not be unique and is never an identifier (U28). The workbook's own `form_id` is kept in `settings` and used only to name default data tables.

### 7.2 `ImportTemplate`

```php
class ImportTemplate
{
    /**
     * First upload and every replacement. Returns the queued operation; `context.revision_id` names the revision.
     *
     * @throws AccessDenied|OwnerInactive|OwnerArchiving
     * @throws MissingPrecondition       no language is installed
     * @throws InvalidWorkbookUpload     missing, not .xlsx, too large or empty; nothing is stored
     * @throws OperationAlreadyRunning   an import of this template is queued or running; nothing is stored
     * @throws OperationDispatchFailed   the run is recorded as failed and its revision kept
     */
    public function handle(Actor $by, Template $template, WorkbookUpload $file): Operation;
}
```

Steps, in order:

1. `ConfiguredModels::validateUser($by->platformUser())`, then `AccessGate::authorize($by, Ability::TemplatesManage, Access::Change, $template)`. `Operations::start()` asks again; asking first means a denied user causes no file write.
2. `MissingPrecondition` if `odk_languages` is empty. Upload checks of [section 3.3](#33-where-issues-are-stored-and-returned).
3. If `Operations::active($template, LockKind::TemplateImport)` is unexpired, throw `OperationAlreadyRunning::heldBy($id)`. A cheap early refusal; step 6 is the authority.
4. A short transaction: `TemplateLock::exclusive()`, allocate the number, create the revision (`checksum`, `original_filename`, `created_by = $by->platformUser()?->getKey()`).
5. Outside any transaction, store the file: `$revision->addMedia($path)->preservingOriginal()->usingFileName(…)->toMediaCollection(TemplateRevision::WORKBOOK_COLLECTION)`.
6. `Operations::start(OperationType::TemplateImport, $template, $by, context: ['revision_id', 'revision_number', 'checksum', 'original_filename'], job: fn (Operation $o) => ImportTemplateJob::for($o), within: $within)`.
7. If step 6 throws anything other than `OperationDispatchFailed`, delete the revision (its file goes with it) and rethrow. This is the C2 rule "the file is stored before `start()`; if `start()` throws, the caller removes it".

**The `$within` closure** runs inside the starting transaction, with the lock just taken. It calls `TemplateLock::exclusive($template)` and confirms with a locking read that the revision of step 4 still exists with `imported_at` NULL, throwing `LogicException` otherwise, which rolls the lock back. It writes nothing. The revision cannot be created here, as the C2 design sketched: its file must be on the disk before the job can run (a `sync` queue runs the job inside `start()`), and no disk write, which is an HTTP call on S3, may happen inside the starting transaction.

**What a concurrent replacement gets.** `OperationAlreadyRunning`, with the holder's operation id, a safe translated message (`odk-link::operations.refusals.already_running`), no revision row and no stored file. It is thrown whether the first import is queued or running (U4), and also when the second request arrives while the first one's start is still uncommitted (lock-wait timeout, mapped by `Operations`).

### 7.3 `ImportTemplateJob`

`Jobs\ImportTemplateJob extends Operations\OperationJob`, exclusive (not shared), constructor inherited (ids only). `ImportTemplateJob::for(Operation $operation): self`. The revision id is read from the operation's context.

`run(OperationHandle $handle)`:

| Step | `step` | Work | In a transaction |
| --- | --- | --- | --- |
| 1 | `reading` | `checkpoint`. Load template and revision; a missing revision or file fails with `revision_missing`. Identical checksum: go to step 6 with the short path of [section 6](#6-revisions). Copy the file from the disk to a local temporary file (removed in `finally`) | No |
| 2 | `validating` | `WorkbookReader::read`, `WorkbookParser::parse` with the installed tags, `WorkbookValidator::validate` | No |
| 3 | `validated` | `checkpoint` with `counts: [errors, warnings]` and `context: [issues]`. Any error: `fail()` with `workbook_invalid` and return | No |
| 4 | `checking_with_central` | `checkpoint` **before** the call. `WorkbookChecker::check($template, $path)`. Outcome per [section 8](#8-central-workbook-check) | No: never inside one |
| 5 | `applying` | `checkpoint` with the issues so far | No |
| 6 | `applied` | `Operations::write($handle, fn () => …)`: `TemplateImporter::apply()`, the final `checkpoint` and `complete()` of [section 4.4](#44-write-order-inside-the-transaction). `ImportRefused` is caught outside `write()`, its issues checkpointed, and the run failed with `workbook_invalid` | Yes, the one transaction |

- **Guarded writes.** Every domain write of the run is inside the one `Operations::write()`. `complete()` is called inside it, so a superseded worker's content rolls back with its failed completion. `OperationSuperseded` is never caught by the job.
- **Classified failures** are ended with `$operations->fail($handle, new OperationFailure(…))` followed by `return`: a thrown exception becomes `unexpected` in `OperationJob`.
- **Longest step.** Step 6 is the only long one and is bounded by [section 10](#10-performance). Step 4 is bounded by the checker's HTTP timeout (C5: below half of `running_timeout`).

### 7.4 Counts and report

`TemplateImportReport` holds the issues found at apply time and the counters, and gives `counts(): array<string, int>` for `complete()`: `modules_created`, `modules_retired`, `rows_created`, `rows_updated`, `rows_removed`, `rows_retired`, `lists_created`, `lists_removed`, `lists_retired`, `choices_created`, `choices_updated`, `choices_removed`, `choices_retired`, `texts_created`, `texts_updated`, `texts_removed`, `attachments_created`, `attachments_removed`, `variables_created`, `variables_retired`, `forms_synced`, `forms_marked`, `forms_skipped_inactive`, `errors`, `warnings`. `changed()` is true when any content counter is above zero or the settings changed.

### 7.5 Events and notifications

```php
final readonly class TemplateImportCompleted implements ShouldDispatchAfterCommit
{
    public function __construct(
        public int $templateId, public int $revisionId, public int $revisionNumber, public int $operationId,
        public ?int $ownerId, public ?int $requestedBy,
        public bool $changed, public bool $centralChecked, public int $warnings,
    ) {}
}

final readonly class TemplateImportFailed implements ShouldDispatchAfterCommit
{
    public function __construct(public int $templateId, public ?int $revisionId, public int $operationId, public string $failureCode, public ?int $requestedBy) {}
}
```

- `TemplateImportCompleted` is handed to `complete()` and dispatched after the transaction commits.
- `TemplateImportFailed` is dispatched by `Listeners\AnnounceTemplateImportFailure`, on `OperationFailed` with `type = template_import`. One place covers every way a run fails: the job, a dispatch error, a takeover and the sweeper. It never notifies.
- Failure notification is C2's, unchanged: administrators and the requester, once per cause, a safe sentence (U30, U31).
- Success: `Listeners\SendTemplateImportCompletedNotification` sends one non-persistent `OperationNotification` (`id` `template_import_completed`, the template title, the warning count, `operationId`) to the requester, or to the administrators when the run had none (`NotificationRecipients::forActor()`). A notifier that throws is logged through `Redactor` and changes nothing ([question 6](#13-open-questions-and-risks)).
- Nothing is deployed, republished or sent to Central for any form (D14, L14, F14, F21).

### 7.6 Failure codes

Added to `resources/lang/en/operations.php` under `failures`:

| Code | Global | Params | Sentence |
| --- | --- | --- | --- |
| `workbook_invalid` | No | `errors` | "The workbook has :errors problem(s) and was not imported. The template is unchanged." |
| `workbook_rejected_by_central` | No | — | "ODK Central did not accept the workbook. The template is unchanged." |
| `central_check_unavailable` | Yes | — | "The workbook could not be checked with ODK Central, so it was not imported. The template is unchanged." |
| `revision_missing` | No | — | "The uploaded workbook is no longer stored. Upload it again." |

Existing codes that also apply: `unexpected`, `timed_out`, `dispatch_failed`, `subject_missing`, `owner_inactive` (a private template whose owner went inactive).

### 7.7 Three workers

There is one job per import and it fans nothing out, so the number of workers cannot change the result (L63, F15). What the design guarantees, and the test that shows each:

| Situation | Behaviour |
| --- | --- |
| Two more workers receive the same job (a redelivery) | `claim()` returns null for both; they log and exit without a query on a content table |
| A second upload while the first is queued or running | Refused at `start()` (7.2) |
| Another reader during step 6 | Sees the old content whole, then the new content whole. Never a mixture: one transaction |
| The worker dies in step 6 | The transaction rolls back. The run expires and is closed as `timed_out` by the next start or the sweeper. Content is the last good revision's |
| A takeover while the first worker is inside step 6 | The takeover's closing update waits on the operation row that `write()` locked. Either the first worker commits and completes (the takeover then finds a finished run and starts a new one), or the wait times out and the start is `OperationAlreadyRunning` |
| A superseded worker reaches step 6 late | `write()` finds no row for its attempt and throws `OperationSuperseded` before any content query |

## 8. Central workbook check

```php
namespace Stats4sd\OdkLink\Core\Central;

interface WorkbookChecker
{
    /**
     * Asks ODK Central to convert the workbook, on a test copy in the platform's own project that no team
     * draft and no earlier revision shares. Leaves nothing behind that the platform reads later.
     * Never throws for a Central or transport failure: that is a result. Never called inside a transaction.
     */
    public function check(Template $template, string $workbookPath): WorkbookCheckResult;
}

enum WorkbookCheckStatus: string
{
    case Passed = 'passed';                // accepted, possibly with warnings
    case Rejected = 'rejected';            // Central returned conversion errors
    case Unavailable = 'unavailable';      // timeout, 5xx, authentication failure
    case NotConfigured = 'not_configured'; // no Central URL or credentials, or no real checker bound
}

final readonly class WorkbookCheckResult
{
    /**
     * @param  list<WorkbookIssue>  $issues   `central_error` and `central_warning`, source Central
     * @param  array{status?: int, code?: string, message?: string}|null  $central  For OperationFailure::$central
     */
    public function __construct(public WorkbookCheckStatus $status, public array $issues = [], public ?array $central = null) {}
}
```

Bound in the container as a singleton by the core provider.

**What C3 ships.**

- `Central\UnavailableWorkbookChecker`, the binding in `src/`. It makes no request and returns `NotConfigured`.
- `tests/Support/Central/FakeCentralWorkbookChecker`, for the suites only. It posts the file with the `Http` facade to `POST /v1/projects/{id}/forms?publish=false&ignoreWarnings=false`, which `FakeOdkCentral` answers, and maps the answer: 200 → `Passed`; 400.15 → `Rejected` with one `central_error`; 400.16 → `Passed` with `central_warning`s (and a second request with `ignoreWarnings=true`); a connection failure, 5xx or 401 → `Unavailable`. The fake does not convert workbooks, so rejections and warnings are injected with `failNext('POST', '/projects/*/forms', 400, 400.15, …)`. No transport code ships in `src/` before C5 owns it.

**What production does between C3 and C5. Recommended: fail closed, with an explicit opt-out that is recorded on every run.**

| `import.central_check` | Result is `NotConfigured` or `Unavailable` |
| --- | --- |
| `required` (default) | The run fails with `central_check_unavailable`. Nothing is imported. This matches what `odk-link:check` already tells a host with no `ODK_URL`: "template checks … will be refused until it is" |
| `skip` | The import proceeds. The run carries the warning `central_check_skipped`, `TemplateImportCompleted::$centralChecked` is false, and the completion notification says so |

It never passes silently in either mode. The reference app sets `skip` (`ODK_LINK_CENTRAL_CHECK=skip` in its config default) so step 7a and manual testing can import before C5; a production host that installs an unfinished branch gets the refusal. This is [question 4](#13-open-questions-and-risks), a user decision. After C5 the same key decides what an outage does.

A `Rejected` result fails the run with `workbook_rejected_by_central` in both modes.

**What C5 must connect.**

- Bind `WorkbookChecker` to a class on the rebuilt client: bounded timeout below half of `operations.running_timeout`, one reauthentication on 401.2, no blind retry of the upload.
- Ensure the platform project (A5, `odk_projects` row with no owner) on demand.
- Isolation: Central takes the form id from the workbook, so the checker must send a copy whose `settings.form_id` is rewritten, to the template's `central_form_id` or to a per-check id that it deletes afterwards. It must send `ignoreWarnings=false` first: a rejection (400.15) or a warning refusal (400.16) then creates nothing on Central.
- Map 400.15 to `Rejected`, 400.16 to warnings, everything else to `Unavailable` with `central` filled for the failure entry. Pass Central's text through `Redactor`.
- Replace `FakeCentralWorkbookChecker` in the suites with the real class against `FakeOdkCentral`, and prove it on a disposable Central.

## 9. Distribution and forms

None of these is an operation: each is one short transaction with no remote call. Each takes `TemplateLock` first.

### 9.1 Abilities

Only the nine existing abilities are used. Where none names the action, the closest is taken; the user decides on new abilities after C3.

| Action | Ability | Access | Asked about | Fit |
| --- | --- | --- | --- | --- |
| `CreateTemplate` | `templates.manage` | Change | Platform, or the named owner for a private template | Exact |
| `InspectTemplateWorkbook` | `templates.manage` | Change | The template, else platform or the named owner | Exact |
| `ImportTemplate` | `templates.manage` | Change | The template | Exact (`OperationType::ability()`) |
| Viewing a revision, an import operation, downloading a workbook | `templates.manage` | View | The template | Exact (built in C2) |
| `SetModuleSettings` | `templates.manage` | Change | The module | Exact |
| `SetChoiceListSettings` | `choiceLists.manage` | Change | The list | Exact |
| `DistributeTemplate` | `templates.publish` | Change | The template | **Closest.** Read as "make a template available to owners" |
| `WithdrawTemplate` | `templates.publish` | Change | The template | **Closest.** The reverse of the above |
| `CreateForm` | `forms.deploy` | Change | The template, with the owner named | **Closest.** C2's default: a team's form structure is `forms.deploy` at owner scope, as `DeleteForm` is |
| `SyncFormWithTemplate` | `forms.deploy` | Change | The form | **Closest.** Same reason |

### 9.2 `SetModuleSettings` and `SetChoiceListSettings`

```php
class SetModuleSettings
{
    /** @throws AccessDenied|OwnerInactive|ModuleSettingsRefused */
    public function handle(Actor $by, Module $module, bool $isOptional, bool $isReplaceable, ?string $label = null): Module;
}

class SetChoiceListSettings
{
    /** @throws AccessDenied|OwnerInactive|InvalidArgumentException  for an owner's own list */
    public function handle(Actor $by, ChoiceList $list, bool $ownersMayAdd, bool $ownersMayHide): ChoiceList;
}
```

- Optional and replaceable are independent. An import never writes either (L20, F32).
- `ModuleSettingsRefused` (new exception, `reason()`): `owner_module` for a module an owner created; `replacements_exist` when `isReplaceable` goes to false while an owner variant of the module exists (A1), with the owner ids.
- Optional → mandatory: every form of the template that has the module excluded gets `included = 1`, and those forms are marked (D15: a mandatory module cannot be left out).
- Mandatory → optional: no form changes. Existing selections stay included.
- Unchanged values write nothing and mark nothing. A real change to either flag marks the template's forms that are affected: those re-included, and for `isReplaceable` none (it changes what a team may do, not the form).
- `SetChoiceListSettings` is not named in section 4 but A2 puts the two permissions under C3 and the import must be shown to preserve them; without an action only a factory could set them.

### 9.3 `DistributeTemplate` and `WithdrawTemplate`

```php
class DistributeTemplate
{
    /** @throws AccessDenied|OwnerInactive|TemplateNotAvailable */
    public function handle(Actor $by, Template $template): DistributionResult;
}

final readonly class DistributionResult
{
    /** @param list<int> $created Form ids. */
    public function __construct(public array $created, public int $existing, public int $notEligible, public int $inactive) {}
}

class WithdrawTemplate
{
    /** @throws AccessDenied|OwnerInactive */
    public function handle(Actor $by, Template $template): Template;
}
```

`DistributeTemplate`:

- Refused with `TemplateNotAvailable` (new exception, `reason()`): `withdrawn`, or `not_imported` when `current_revision_id` is NULL.
- **Privacy first.** A private template's only candidate is its own owner. No other owner is even asked `receivesTemplate()`.
- A shared template's candidates are the rows of the configured owner model, read with `lazyById()`. An owner is skipped and counted when `isActiveOwner()` is false, then when `receivesTemplate($template)` is false.
- Each remaining owner without a form gets one through `Imports\Template\FormCreator` (9.4), one transaction per owner, so a late failure keeps the forms already made and a second run finishes the rest. An owner that has a form is counted as `existing`.
- It does not go through `CreateForm`'s gate: an admin distributing a template must not need a `Change` grant on every team (D27–28). It was authorised once, on the template.
- Synchronous: two bulk inserts per owner and nothing remote (the measured 1.7 s in F14 was the deploy).

`WithdrawTemplate` sets `withdrawn_at = now` when it is NULL and is otherwise a no-op. Afterwards `CreateForm` and `DistributeTemplate` refuse; existing forms keep working, are still synced and marked by imports, and can still be built. Imports are still allowed. Reversal is [question 12](#13-open-questions-and-risks).

### 9.4 `CreateForm`

```php
class CreateForm
{
    /** @throws AccessDenied|OwnerMismatch|OwnerInactive|TemplateNotAvailable */
    public function handle(Actor $by, Template $template, Model&FormOwner $owner): Form;
}
```

1. **Privacy first**: `AccessGate::authorize($by, Ability::FormsDeploy, Access::Change, $template, $owner)`. For a private template of another owner the gate throws `OwnerMismatch` before the host's authoriser is asked anything. For a shared template the request is that owner's. An inactive owner is `OwnerInactive`.
2. `TemplateNotAvailable`: `withdrawn`, `not_imported`, or `not_eligible` when `$owner->receivesTemplate($template)` is false.
3. `FormCreator::create($template, $owner)`, in a transaction under `TemplateLock::shared()`:
   - an existing form for `(template_id, owner_id)` is returned unchanged (D3; a unique-key race is caught and resolved the same way);
   - else insert the form with `title = $template->title` and `central_form_id = $template->central_form_id` (unique per owner because an owner has one form per template; the template's own test copy is in a different project);
   - seed one `odk_form_modules` row per non-retired template module, in template order, `position` 1…n, `included = ! is_optional` (D15).
4. Nothing is deployed, no operation is started, no project is provisioned, `stale_since` stays NULL (a form with no build needs no hint).

`FormCreator` repeats the privacy and activity checks itself, so `DistributeTemplate` cannot bypass them.

### 9.5 `SyncFormWithTemplate`

```php
class SyncFormWithTemplate
{
    /** @throws AccessDenied|OwnerInactive */
    public function handle(Actor $by, Form $form): FormSyncResult;   // gate, then FormModuleSynchroniser::sync([$form])
}

final class FormModuleSynchroniser     // Imports\Template; called by the import at step 15 and by C6's deploy
{
    /** @param iterable<Form>|null $forms  Null: every form of the template. */
    public function sync(Template $template, ?iterable $forms = null): FormSyncResult;
}

final readonly class FormSyncResult { /** @param list<int> $synced  @param list<int> $skippedInactive */ public array $synced; public array $skippedInactive; public int $modulesAdded; }
```

**Insertion rule** (L15, F6), per form, with the template's non-retired modules in template order:

1. For each template module with no row in the form, in template order: its **predecessor** is the nearest earlier template module that has a row in the form (rows added earlier in this same pass count).
2. With a predecessor at position *p*: every row of the form with position greater than *p* moves up by one, and the new row takes *p* + 1. An owner's own module that sat directly after the predecessor is now after the new module. With no predecessor the new row takes position 1 and every row moves up.
3. `included = ! is_optional`.
4. Rows that exist are never moved relative to each other, never re-included and never removed. A deselected module stays deselected (F6). A retired module's row is left as it is; C4's resolver skips it.
5. Positions are renumbered 1…n only for a form that gained a row.

For `template-v2.xlsx`: `assets` goes directly after `household` and before `crops` in every form, whatever the form did with `crops`.

**Inactive owners** (L22): a form whose owner is missing or reports `isActiveOwner() === false` is skipped entirely: no row added, not marked, counted in `forms_skipped_inactive`. No exception. It catches up when C6's deploy syncs it after the owner is active again. Owners are loaded in one `whereIn`, so a soft-deleted owner is simply absent and is skipped.

**Marking affected forms.** `Support\MarkFormsStale` writes `odk_forms.stale_since` (`COALESCE(stale_since, :now)`, so the earliest unbuilt change wins) and `stale_reason` (set only when NULL), with `forceFill`-style query updates. C3 ships the class with `forTemplate(Template, string $reason, array $exceptFormIds = [])` and `forForms(array $formIds, string $reason)`; C6 extends it. Reasons used in C3: `template_import`, `module_settings`.

- An import marks every form of the template that belongs to an active owner **when `TemplateImportReport::changed()` is true**, and none otherwise. An identical upload and a re-import of unchanged content mark nothing.
- It is a hint. C6 decides by `input_hash`, so marking a form whose own modules did not change costs one comparison and can never cause a publish (D14).

**Cost.** The synchroniser loads the template's forms, their owners and all their `odk_form_modules` rows in three queries, computes in memory, and writes one bulk insert, one `CASE` update of positions per 500 changed rows and one update for the marks. The query count does not grow with the number of forms.

## 10. Performance

`tests/Support/Workbooks/WorkbookBuilder` writes a workbook with PhpSpreadsheet into the test's temporary directory. Nothing binary is committed.

```php
WorkbookBuilder::large(questions: 400, languages: ['en', 'fr', 'es', 'pt'], modules: 10, lists: 40, choicesPerList: 8, repeats: 4)->saveTo($path);
WorkbookBuilder::minimal()->module('people')->question('text', 'full_name', ['en' => 'Name'])->…   // for the cases with no fixture
WorkbookEditor::open($fixture)->setCell('survey', 'D3', 'Name')->removeSheet('settings')->saveTo($path);   // edit or re-save a fixture
```

The large workbook: 400 questions over 10 modules, including one group per module and four repeats (one nested); labels in four languages on every question, hints on a third, constraint messages on a tenth; 40 lists of 8 choices, one cascading pair; one CSV and one image attachment; a `bind::` column. About 2,700 survey text cells and 1,280 choice text cells.

`tests/Performance/LargeWorkbookImportTest` (Pest group `performance`, in the normal core run) measures with `DB::listen` (count and statement type), `hrtime` and `memory_get_peak_usage(true)` around the job's `handle()`:

| Measure | F15, old code | Threshold asserted |
| --- | --- | --- |
| First import, queries | not recorded (41 s) | ≤ 250 |
| First import, time | 41 s | < 10 s |
| Re-import of the same content (re-saved bytes), queries | 47,519 | ≤ 60, of which 0 write to a content table |
| Re-import, time | 55 s | < 5 s |
| Replacement with 40 questions and 20 choices changed, queries | — | ≤ 250 |
| Same replacement with 50 forms on the template | — | at most 12 more queries than with none |
| Peak memory above the pre-import baseline | — | < 128 MB |
| `InspectTemplateWorkbook` on the same file | — | 1 query, < 3 s |

Query counts are deterministic and are the real gate. The time limits are loose enough for CI; the measured times go in the change log. If a limit is missed, the plan is reviewed before the limit is raised.

## 11. Test plan

Core tests live under `packages/odk-link-core/tests`. Every database test runs on MySQL in the suite's wrapping transaction unless marked **2C** (two connections, `WithoutWrappingTransaction`, cleans up what it commits).

### 11.1 Proof items

| Proof item | Test file | Asserts | PR |
| --- | --- | --- | --- |
| Import the same file twice with stable content ids | `Unit/Imports/Template/RepeatImportTest` | [Section 4.2](#42-proof-of-stable-ids) | C3b |
| Identical upload adds history only | `Unit/Imports/Template/RevisionsTest` | Same bytes twice: two revisions, two succeeded operations, pointer on the second, no parse (reader spy not called), nothing marked | C3b |
| Replace it under three workers | `Unit/Imports/Template/WorkerCountTest` **2C** | Import v1, start v2, run three instances of the job: one claims, two exit with no content query. Final content equals the one-worker dump | C3c |
| Compare one-worker results | Same | A normalised dump (every content table, ids and timestamps removed, ordered by natural key) of a one-worker run on a second template equals the three-worker one | C3c |
| Concurrent replacement is refused | `Unit/Actions/ImportTemplateTest`; `Unit/Imports/Template/ConcurrentImportTest` **2C** | Second `handle()` while queued and while running: `OperationAlreadyRunning`, one revision, one stored file. 2C: see 11.4 | C3b |
| Inject a failure; last good revision and owner data usable | `Unit/Imports/Template/ImportFailureTest` | Dataset of failure points: reader throws, Central unavailable, Central rejects, `DefaultDataStructures` throws after the sweep, `complete()` superseded. Each: `DeletionScenarios::counts()` and a content dump equal the pre-import ones, `current_revision_id` unchanged, the current workbook downloads, the team's hide, text, replacement and module selection intact, lock free, a new upload starts | C3b |
| Cascade filters | `Unit/Imports/Workbook/ChoiceFilterKeyTest`, `Unit/Imports/Template/ChoiceIdentityTest` | [Section 2.8](#28-cascade-filter-columns) on v1; ids of `district/central` north and south stable; a choice moved to another parent keeps its id | C3a, C3b |
| Renamed or missing choices | `Unit/Imports/Template/ReplacementTest` | v1 → v2: `wage` removed or retired, `salary` new id, `feed` removed, `possible_rename` for both renames, `yn` created with `1` and `0` as strings | C3b |
| Unknown languages | `Unit/Imports/Workbook/WorkbookLanguagesTest` | `unknown-language.xlsx`: one `language_unknown`, both sheets' columns listed; the table of [section 2.6](#26-languages) | C3a |
| Headers | `Unit/Imports/Workbook/WorkbookHeadersTest` | `bind::odk:length` reaches `extra` under that exact header; `Label::Espanol (es)` is a label; duplicate and blank headers; asset workbooks with hundreds of empty header cells | C3a |
| Zero values | `Unit/Imports/Workbook/CellValueTest`, `Unit/Imports/Template/FirstImportTest` | The table of [section 2.3](#23-cell-values-zero-and-blank); `default` is `'0'` on the four v1 rows and NULL elsewhere; choice names `'1'` and `'0'`; a `required` expression is stored whole | C3a, C3b |
| Unlinked attachments | `Unit/Imports/Template/AttachmentDefinitionsTest` | v1 creates `villages.csv`, `farms.csv`, `logo.png` unlinked with `attachment_unlinked`; the import succeeds; linked, unlinked and obsolete definitions through a replacement | C3b |
| Four-language, 400-question workbook against F15 | `Performance/LargeWorkbookImportTest` | [Section 10](#10-performance) | C3c |

### 11.2 Findings

| Finding | Test file | Asserts |
| --- | --- | --- |
| F1 | `RepeatImportTest`, `ChoiceIdentityTest` | Unfiltered choices keep ids, hides and owner text on re-import |
| F2 | `Unit/Imports/Template/OwnerContentProtectionTest` | A team's replacement variant of a template module has the same rows before and after a replacement, including when the module leaves the workbook |
| F3 | `Unit/Imports/Template/SweepScopeTest` | Another template's empty list and an owner's empty list survive; a failing import leaves every label in place |
| F4 | `Unit/Imports/Template/TextsTest` | One text row per item, field and language for a list used by two modules; all three languages present on a filtered choice |
| F6 | `Unit/Actions/SyncFormWithTemplateTest`, `Unit/Imports/Template/FormSyncOnImportTest` | A deselected module stays deselected through two imports; `assets` lands after `household` in the import's own transaction, not on a later save |
| F11 | `WorkbookHeadersTest`, `CellValueTest`, `FirstImportTest`, `Unit/Imports/Template/SettingsTest` | Every item F11 lists is stored: `required` expression, `default` 0, `repeat_count` 0, `trigger`, `guidance_hint`, `bind::`, `body::`, `instance::`, `default_language`, `instance_name`, `style`, `form_id`; choice order is workbook order; a name with a space is refused, not rewritten |
| F14 | `Unit/Actions/CreateFormTest`, `DistributeTemplateTest` | `Http::fake()` and `Queue::fake()`: no request and no job from either |
| F15 | `WorkerCountTest`, `ImportFailureTest`, `LargeWorkbookImportTest` | One job; no flag left by a failure (a second import after a failed one gives exactly the workbook's content); the thresholds |
| F16 | `AttachmentDefinitionsTest` | Definitions carry a `source`; an obsolete unlinked one is removed on the next import; no sweep flag exists |
| F17 | `SweepScopeTest` | The sweep runs for a template with no choices sheet and for a list with no choice |
| F21 | `Unit/Jobs/ImportTemplateJobTest` | A completed import started no other operation and left every form's build pointers alone |
| F26 | `AttachmentDefinitionsTest` | (a) unlinked, (b) linked to a choice list or entity list, (d) question removed: the replacement succeeds each time. (c) is C6's |
| F28 | `Unit/Imports/Workbook/WorkbookStructureTest`, `ReplacementTest` | Closing rows are `__end:{opener}`; a trailing note keeps its module and id when rows are added above it; no generated module |
| F32 | `Unit/Imports/Template/ModuleSettingsPreservedTest` | A `localisable_module` column changes nothing and raises `column_ignored`; settings made with `SetModuleSettings` survive a replacement |
| F34 | `RevisionsTest` | Revision 1's file exists and downloads while revision 2 is queued and after it is imported |
| F37 | `Unit/Imports/Workbook/WorkbookValidatorTest`, `FirstImportTest` | `unused-choice-list.xlsx`: warning, importable, and the list `colours` is imported |
| U1 | `Unit/Actions/InspectTemplateWorkbookTest`, `ImportTemplateTest` | No file, a text file renamed `.xlsx`, a `.csv`, no `survey` sheet, an empty sheet: `InvalidWorkbookUpload` or an issue, never another exception |
| U2 | Same | Missing, wrong extension, over the size limit, empty: each its `reason()` |
| U3 | `ImportTemplateTest` | One action for first upload and replacement; the title and `central_form_id` are the same after a replacement; local issues carry `source = local` |
| U4 | `ImportTemplateTest`, `ConcurrentImportTest`, `Unit/Deletion/DeletionGuardTest` (existing) | Second import refused; `DeleteTemplate` during an import refused with `operation_active` |
| U27 | `Unit/Imports/Template/CentralCheckTest` | A workbook with a local error makes no request to the fake |
| U28 | `Unit/Actions/CreateTemplateTest` | Two templates with one title; `central_form_id` differs and ignores the title and the workbook's `form_id` |
| U29 | `WorkbookValidatorTest` | No `module` column, a choice with no label, an unknown language: each reported |
| U30 | `ImportTemplateJobTest` | A failed run is `failed` with its code, the revision is `failed`, the template still shows its previous current revision; one `TemplateImportFailed` |

`WorkbookValidatorTest` has one dataset row per file in `workbooks/malformed`, asserting the exact set of error codes: `duplicate-question-names` → `duplicate_question_name`; `unbalanced-group` → `unclosed_begin`; `unbalanced-repeat` → `unbalanced_end`; `missing-choice-list` → `choice_list_missing`; `duplicate-choices` → `duplicate_choice`; `or-other` → `or_other_unsupported`; `unknown-language` → `language_unknown`; `missing-module-key` → `module_missing` with rows 3 and 4. A last row feeds all eight problems in one built workbook and expects all eight codes together.

### 11.3 Ledger rows

| Row | Final proof | Asserts |
| --- | --- | --- |
| L12 | `OwnerContentProtectionTest` | `DeletionScenarios::teamFormOn()` on an imported v1, then v2, then a workbook with the team's replaced module and hidden choice's list removed: every owner row, variant, list, choice, hide and text present with its id |
| L13 | `SweepScopeTest` | Row counts of a second template and of an owner's content are unchanged by any import of the first |
| L14 | `FormSyncOnImportTest` | Changed import: forms synced and `stale_since` set; nothing queued, no request, build pointers unchanged |
| L15 | `SyncFormWithTemplateTest` | The six cases of the old `XlsformSyncInsertOrderTest`: after predecessor; first when it has none; two new modules in order; team order preserved; an owner module after the predecessor; a new optional module excluded |
| L16 | `ChoiceIdentityTest` | Ids, hides and team text kept for unfiltered choices, for the same name under two filters and for a choice with an empty filter |
| L17 | `ReplacementTest`, `ChoiceIdentityTest` | A removed template choice leaves the definition; a kept one is updated; an owner choice of the same name in the same list is neither matched nor changed; a build manifest (factory) is untouched |
| L18 | `TextsTest` | One row per item, field, language; no template text on an owner choice or row |
| L19 | `TextsTest` | A label blanked on a choice that has team text: template text removed, team text kept, `source_text_removed` |
| L20 | `ModuleSettingsPreservedTest`, `Unit/Actions/SetModuleSettingsTest` | Import ignores `localisable_module`; the action sets the two flags independently |
| L22 | `FormSyncOnImportTest` | An archived team and a team whose row is gone from the query: skipped, counted, import succeeds, their rows untouched |
| L26 | `ReplacementTest`; README | `possible_rename` with `owner_content = true` when the old choice had team text; the old choice is retired with that text; the limitation is in the README |
| L27 | `SettingsTest` | The nine cases of the old `XlsformTemplateSettingsTest`: any column order; missing or blank gives NULL; a new file without the value clears it; no settings sheet keeps both; `title`, `central_form_id`, `withdrawn_at` never change |
| L55 | `ImportFailureTest` | After each failure point the lock is free and the content is the previous revision's |
| L56 | `AttachmentDefinitionsTest` | Unlinked, linked and obsolete sources through a replacement |
| L63 | `WorkerCountTest` | Equal dumps for one and three workers |
| L65 | `WorkbookValidatorTest`, `Unit/Imports/Workbook/ModuleAssignmentTest` | `module_missing` lists rows 3 and 4 (one empty, one of spaces); a workbook with no `module` column is `column_missing` |
| L85 | `Unit/Imports/Template/DataStructuresTest` | v1: mappings for `''`, `/crop_rep`, `/crop_rep/plot_rep`, `/asset_rep`, each with a table and its variables; v2: `/asset_rep` mapping removed, its table kept, `n_children` retired, `n_under5` created; an override survives a replacement; a second template overridden onto the first's table keeps both mappings and reports a type conflict |

L23 and L102 are 7a's. C3 gives L23 its base: `ImportTemplate` is the one entry point.

### 11.4 Concurrency test design

`ConcurrentImportTest` and `WorkerCountTest` use `WithoutWrappingTransaction` and the `mysql_second` connection of `ConcurrentStartTest`, and delete their templates, revisions, operations, forms, teams, media rows and files in `afterEach`.

1. **Refusal across connections.** A starts an import and commits. B starts one: `OperationAlreadyRunning` with A's id, and B's revision row and file are gone.
2. **Atomic visibility.** A's job runs step 6 with a `TemplateContentWriter` double that, after writing rows, pauses by calling a closure. Inside the closure B counts the template's survey rows and reads `current_revision_id`: the old values. A commits. B reads the new ones.
3. **Takeover against an open write.** A is paused inside step 6. The clock travels past `expires_at`. B, with `innodb_lock_wait_timeout = 1`, starts an import: `OperationAlreadyRunning`. A resumes and completes; its content is committed. B starts again: accepted.
4. **Superseded worker.** With the wrapping transaction (no second connection needed): claim, expire, start a new run; the first job's step 6 throws `OperationSuperseded` before any content query, and the second run's result stands.
5. **Owner mutation against the sweep.** A is paused in step 6 holding the template lock. B, with a one-second lock wait, calls `TemplateLock::shared()` and times out. This fixes the contract C4 must follow.

No sleeps beyond the one-second lock wait, no threads, no child processes. The reference app's end-to-end run with three real `queue:work` processes stays a manual step of the plan's release checks.

### 11.5 `expectGuarded()`

Once per new action, in its own test file:

| Action | Ability | Subject | Access |
| --- | --- | --- | --- |
| `CreateTemplate` | `templates.manage` | A shared template as the platform-scope stand-in; a separate test for a named owner | Change |
| `InspectTemplateWorkbook` | `templates.manage` | A private template | Change |
| `ImportTemplate` | `templates.manage` | A private template | Change |
| `SetModuleSettings` | `templates.manage` | A module of a private template | Change |
| `SetChoiceListSettings` | `choiceLists.manage` | A list of a private template | Change |
| `DistributeTemplate` | `templates.publish` | A private template | Change |
| `WithdrawTemplate` | `templates.publish` | A private template | Change |
| `CreateForm` | `forms.deploy` | A private template, with the owner as the call's second parameter (so a forged owner is `OwnerMismatch`) | Change |
| `SyncFormWithTemplate` | `forms.deploy` | A form | Change |

A private template is used so that cases 3 and 4 of `expectGuarded()` (forged owner, inactive owner) run. `CreateFormTest` adds the shared-template case by hand.

### 11.6 Skipped expectations restored

All 22 `restoreIn('C3', …)` call sites. Each is rewritten in place against the new classes and its `->skip()` removed; none is deleted. Three change their expected behaviour, marked **changed**.

| Skipped test | Restored by | PR |
| --- | --- | --- |
| `Unit/Imports/GetsModuleNamesPerRowTest` › resolves the module by the row's module column (L65) | `ModuleAssignmentTest` | C3a |
| `Unit/Imports/XlsformTemplateChoiceListImportTest` › ignores non-select rows; › builds a list for a `select_one` row (L18, F37) | `Unit/Imports/Workbook/WorkbookParserChoicesTest` | C3a |
| Same file › records the file a `select_one_from_file` row needs (F16, L56) | `AttachmentDefinitionsTest` | C3b |
| `Unit/Imports/XlsformTemplateSurveyImportTest` › maps the core columns; › bundles non-spec columns; › links the choice list (F11) | `Unit/Imports/Workbook/WorkbookParserSurveyTest`; the stored half in `FirstImportTest` | C3a, C3b |
| Same file › generates a name from the type and row number when the name is blank (F11). **Changed**: a closing row is `__end:{opener}`; any other row with no name is `name_missing` (F28 forbids positional names) | `WorkbookStructureTest` | C3a |
| Same file › treats a row with no name and no type as empty | `WorkbookParserSurveyTest` | C3a |
| `Unit/Imports/XlsformModuleImportTest` › parses the modules out of a real fixture (L15, L65) | `ModuleAssignmentTest` | C3a |
| `Unit/Imports/XlsformTemplateModuleTypeImportTest` › maps a row to a module by the module column (L65) | `ModuleAssignmentTest`; the stored module in `FirstImportTest` | C3a, C3b |
| `Unit/Jobs/PrepareSurveyRowPathsTest` › nests under the group and unwinds; › resets inside a repeat; › clears after the repeat (L85, L95). The second is **changed**: the path keeps the enclosing repeat (`/crop_rep/plot_rep`); the repeat's own path is `ParsedRepeat::$path` | `Unit/Imports/Workbook/WorkbookPathsTest` | C3a |
| `Unit/Services/UpdateXlsformTitleInFileTest` › rejects a workbook without a settings sheet (L27). **Changed**: L27 says such a file keeps the stored values, so it imports with `settings_sheet_missing` ([question 7](#13-open-questions-and-risks)) | `SettingsTest` | C3b |
| `Unit/Listeners/HandleXlsformTemplateAddedTest` › creates the modules and default versions from the workbook (F14, F15) | `ImportTemplateJobTest` | C3b |
| `Unit/Support/ConfiguredIntegrationTest` › records the configured platform user as the importer; › rejects an importer that is not the configured user (F14) | `ImportTemplateTest`: `created_by` and `requested_by` are the actor's user; a user of another class is refused with the `models.user_model` message. Nothing validates the actor's class today (only notification recipients go through `ConfiguredModels::validateUser()`), so `ImportTemplate` calls it on `$by->platformUser()` before step 1 | C3b |
| `Headless/NotificationPipelineTest` › finishes imports and emits domain events with no administrators; › delivers import completion through host recipients with duplicates removed; › propagates success transport failures (L62, U31, P35). The third is **changed**: a notifier that throws is logged and the run stays succeeded | Same file, against `ImportTemplateJob` and the two listeners | C3b |
| `apps/reference/tests/Feature/HostContractsTest` › routes the import notification through the host's administrator policy (L62) | Same file, against a real import in the reference app | C3b |

### 11.7 Fixtures

| Fixture | Use |
| --- | --- |
| `workbooks/template-v1.xlsx`, `template-v2.xlsx` | First import, replacement, sync, data structures, the three-worker comparison |
| `workbooks/malformed/*`, `workbooks/warnings/unused-choice-list.xlsx` | Validator datasets |
| `workbooks/attachments/villages.csv`, `logo.png` | Linked attachment cases |
| `valid-form.xlsx`, `multilang-form.xlsx` | Parser tests re-pointed from the old import tests. Both import cleanly once `fr` is installed |
| `tests/assets/*.xlsx` | Header and module tests on real-shaped files; the two with no `module` column give `column_missing` |
| `tests/fixtures/central/form-draft.json`, `problem-*.json` | Shapes for `FakeCentralWorkbookChecker` |
| **New**, built in the test by `WorkbookBuilder` or `WorkbookEditor`, not committed | No `module` column; no `survey` sheet; module split in two runs; a group crossing a module; mismatched end; language without a tag; unlanguaged column with and without a default; duplicate header; formula cell; a question moved between modules; a list gaining a filter; a re-saved v1; the large workbook |
| **Changed** | `generate-xlsx-fixtures.php` and `duplicate-question-names.xlsx`, only if [question 3](#13-open-questions-and-risks) stands: the second `age` moves to the end so the file has one fault |

`tests/Unit/Fixtures/WorkbookFixturesTest` and `tests/fixtures/README.md` are updated with any fixture change.

## 12. Config, docs, housekeeping

### Config

Added to `packages/odk-link-core/config/odk-link.php`, read with defaults everywhere (a host's published file may predate them), and republished in `apps/reference/config/odk-link.php`:

```php
'import' => [
    'max_file_kilobytes' => 10240,
    'max_rows' => 20000,             // survey and choices rows together
    'max_stored_issues' => 500,
    // What happens when ODK Central cannot check a workbook: 'required' refuses the import, 'skip' imports
    // it and records a warning on the run.
    'central_check' => env('ODK_LINK_CENTRAL_CHECK', 'required'),
],
```

`HostConfiguration` gains one static check, `import.central_check` must be `required` or `skip` (code `import.central_check`), with its row in the section 4.3 table of the C2 design and in `HostConfigurationTest`.

### Queue `retry_after`

Carried over from C2c. Must merge in C3a, before C3b queues the first job.

- **The problem.** `OperationJob::$timeout` is `min(running_timeout − 1, floor(0.9 × running_timeout))`, 540 seconds by default. A queue connection whose `retry_after` is not above that hands a running job to a second worker. With `$tries = 1` the second delivery is failed by the queue, `failed()` calls `Operations::abandon()`, and a run that is still working is closed.
- **`OperationJob::timeoutSeconds(): int`**, a new static holding the formula, used by the constructor and by the check so they cannot drift.
- **Check**, in `HostEnvironment::queueProblems()`, run by `odk-link:check`:
  - connection: `config('odk-link.operations.connection') ?? config('queue.default')`;
  - `sync` driver: the existing `queue.sync` warning, nothing more;
  - a connection with a `retry_after` key (`database`, `redis`, `beanstalkd`): `Precondition::warning('queue.retry_after', "The queue connection [{$name}] hands a job to another worker after {$retryAfter} seconds, but an ODK Link operation may run for {$timeout}. Set its retry_after above {$timeout}, for example " . ($timeout + 120) . '.')` when `retry_after <= timeoutSeconds()`;
  - a connection with no such key (`sqs` uses the queue's visibility timeout): `Precondition::warning('queue.retry_after_unknown', …)` naming the visibility timeout to check by hand.
  - A warning, as asked: the check still exits 0. The consequence is a spuriously failed import, never corrupt content, because the closed run's transaction rolls back.
- **Reference app.** `apps/reference/config/queue.php`: the default of `DB_QUEUE_RETRY_AFTER`, `REDIS_QUEUE_RETRY_AFTER` and `BEANSTALKD_QUEUE_RETRY_AFTER` changes from 90 to 660. The README line that tells the developer to set `DB_QUEUE_RETRY_AFTER=660` becomes a note that it is the default. A reference test asserts `odk-link:check` reports no `queue.retry_after` on the app's configured connection.
- Tests: `Unit/Host/QueueRetryAfterTest` (too low, equal, high enough, `sync`, a connection without the key, the `operations.connection` override).

### Translations

- New `resources/lang/en/import.php`: `issues.*` (one sentence per code of [section 3](#3-validation), plus `unknown`), `upload.*`, `refusals.*` (`TemplateNotAvailable` and `ModuleSettingsRefused` reasons).
- `resources/lang/en/operations.php`: the four failure sentences of [section 7.6](#76-failure-codes); `notifications.import_completed_title`, `import_completed_body`, `import_completed_unchecked`.
- A test asserts every issue code and failure code used in `src/` has a translation.

### Documentation

| File | Change |
| --- | --- |
| `packages/odk-link-core/UPGRADING.md` | A section per PR: the `import` config block; the removed `XlsImport`, `XlsformTemplateValidator`, `XlsformValidationHelper`, `XlsformValidationException`; the two events; workbook rules now enforced (a `module` column and a key on every row, languages written `Name (tag)` and installed, `or_other` refused, `localisable_module` and `localisable` ignored, names never rewritten); `retry_after`; the `ODK_LINK_CENTRAL_CHECK` behaviour until C5 |
| `packages/odk-link-core/README.md` | New sections "Templates and imports" (workbook rules, the issue table, revisions, the rename limitation of L26, what an import never does), "Distributing a template and creating forms", the events; the abilities table extended with [section 9.1](#91-abilities); "What is in the package today" and "Not rebuilt yet" |
| `packages/odk-link-core/CLAUDE.md` | State paragraph; a "Template import (C3)" section: the pure workbook layer, `TemplateImporter` and its write order, the sweep rule "by id from base content only", `TemplateLock`, how to add an issue code (table, translation, test), how to add a table to the import |
| `apps/reference/README.md`, `apps/reference/CLAUDE.md` | Queue default, `ODK_LINK_CENTRAL_CHECK=skip`, how to import a fixture from tinker-free code (a feature test is the example) |
| `tests/fixtures/README.md` | The builder and editor; any fixture change |
| `RESTRUCTURING.md`, the Part C plan, the ledger | Status line and roadmap per PR; the passing test against each ledger row when C3c merges; the change log linked from the plan |

### Reference app

- Republished `config/odk-link.php`. No migration is added, so `PublishedMigrationsTest` is unaffected.
- `config/odk-link.php` default `ODK_LINK_CENTRAL_CHECK` → `skip`, with a comment that it goes back to `required` at C5.
- Feature tests: `Feature/Templates/ImportTemplateTest` (the four seeded profiles: who may create, import, distribute; a real import of `template-v1.xlsx` through the database queue driver with the job run by `queue:work --once`); `Feature/Templates/DistributeTemplateTest` (two teams, `Team::receivesTemplate()`); the restored `HostContractsTest` case.
- `ReferenceAuthorizer` is unchanged: it decides by scope and access, not by ability.

### Other housekeeping

- Deleting the four legacy classes removes the subject of `tests/Unit/Imports/SheetWiringTest.php`, `XlsImportTest.php` and the `validateTypeOrOther` test. Their cases are moved into `WorkbookReaderTest` and `WorkbookValidatorTest`, not dropped; the old files go only once each case has a named replacement. This needs the approval the test rules require, listed in the C3a PR description.
- `DownloadFile::COLLECTIONS` and `StoredFiles` need no change: C3 adds no media collection.
- `tests/Unit/Console/CommandListTest` is unchanged: C3 adds no command.
- `tests/ArchTest.php` gains: `Imports\Workbook` uses no `Illuminate\Database`, no model and no facade; nothing outside `Imports\Template` and `Deletion` deletes from the eleven content tables.
- Pint and PHPStan per directory, as in the root `CLAUDE.md`. PHPStan on a fresh clone before C3b merges, because the provider gains a binding and two listeners.

## 13. Open questions and risks

Each has a default, so nothing blocks implementation. **Three need the user's decision** (1, 4, 6); the rest are defaults to confirm or revisit only if implementation gives a reason.

| # | Question | Recommended default | Alternative | Decision |
| --- | --- | --- | --- | --- |
| 1 | **Renames.** The design says "resolve a rename only with stable identity", and L26 accepts a documented limitation. A workbook has no stable identifier, so an import can only report a possible rename; team text and hides on the old item do not follow | C3 reports `possible_rename`, retires the old item with its owner content, and documents the limitation. No resolving action in C3 | (a) Add `ResolveTemplateRename(by, from, to)` in C3c: an admin confirms a reported pair and the owner text and hides move to the new id. About one more action and five tests. (b) An optional workbook column `renamed_from` that the import honours. A new authoring convention the design does not mention | **User** |
| 2 | **`filter_key`.** The design says "the cascade filter value" without saying which column it is | Derived from the `choice_filter` expressions that use the list ([section 2.8](#28-cascade-filter-columns)), with the single-candidate rule keeping ids when a filter value changes | Join every extra column. Any new extra column would then change every choice's identity | Default |
| 3 | **Module shape.** Nothing in the design says a module's rows must be together or structurally closed | Both are errors. The real workbooks already comply. `duplicate-question-names.xlsx` then has two faults and its generator is adjusted | Warnings, with the rows regrouped silently. Questions would move without the author asking | Default |
| 4 | **Central check between C3 and C5.** No real client exists until C5 | Fail closed (`required`), with `skip` as a recorded opt-out that the reference app uses ([section 8](#8-central-workbook-check)) | Always skip with a warning until C5, no config key. Simpler, but an unfinished branch installed in a host would import unchecked workbooks by default | **User** |
| 5 | **Module label.** `odk_modules.label` is `NOT NULL` and the workbook has no source for it | The key at creation; never changed by an import; editable through `SetModuleSettings(label:)` | The label of the module's first group. Changes when the workbook changes, which the settings rule forbids | Default |
| 6 | **Success notification.** Three skipped expectations and one in the reference app assert that a completed import notifies; C2 built failure notifications only and the design says "report queued, successful and failed work distinctly" | One non-persistent notification to the requester (administrators when there is none) | No notification; the screen follows the operation (D30 polling). The four tests are then re-pointed at the event only | **User** |
| 7 | **No settings sheet.** A skipped test expects a refusal; L27 says stored values are kept | L27 wins: import with a warning. On a first import the default language is then NULL | Refuse on first import only | Default |
| 8 | **Unlinked attachments.** `odk_template_attachments.source` is `NOT NULL` with three values and none means "not decided" | `source = file` with no stored file is "unlinked". The linking and upload action belongs to C6 (files, choice lists) and C8 (entity lists); until then tests link through factories | Add the action `SetTemplateAttachmentSource` in C3c. Its entity-list half cannot be exercised before C8 | Default |
| 9 | **`entities` sheet.** XLSForm declares entity creation there; no column can hold it | Not imported; warning `sheet_ignored`. C8 decides where it is stored and must not let a build drop it silently | Refuse a workbook that has one until C8 | Default; C8 to settle |
| 10 | **`localisable` on the choices sheet.** The design names only `localisable_module`; the real workbooks also have a per-choice `localisable` | Ignored with a warning, like `localisable_module`: A2 makes the permissions admin settings | Keep it as an ordinary extra field. It would then be written into every built form | Default |
| 11 | **Which rows become variables** | Everything except structure rows and `note` | Include `note`. Central lists it as a field, but it never holds an answer | Default |
| 12 | **Reversing a withdrawal** is not designed | Not shipped. `withdrawn_at` can be cleared by a later action | `WithdrawTemplate::handle(…, bool $withdrawn = true)` | Default |
| 13 | **Marking granularity.** "Mark affected forms when inputs change" | Every active owner's form of the template, when the import changed anything at all | Per module: only forms that include a changed module without a replacement. More precise, but lists, settings and mappings are shared, and the hash is what decides | Default |
| 14 | **New folders.** The project rule is no new base folder without approval | `src/Jobs` (the queue job) and `src/Central` (the checker contract, where C5's client will live) | Put the job in `Operations\` and the contract in `Contracts\`, which today holds host-facing contracts only | Confirm with the C3a review |
| 15 | **PhpSpreadsheet is used directly but is not in `composer.json`** (it arrives through `maatwebsite/excel`) | Use it as it is; the test fake already does. No dependency change in C3 | Add `phpoffice/phpspreadsheet` to `require`. Correct in principle, and a dependency change that needs approval | Default |
| 16 | **`.xls` workbooks.** pyxform accepts them | `.xlsx` only | Accept both; the legacy reader has its own cell typing and would need its own value tests | Default |
| 17 | **Default table names** share one namespace across templates (`odk_data_tables (owner_key, name)`) | `form_id`-based with a numeric suffix on collision ([section 4.5](#45-default-data-tables-mappings-and-variables)) | Prefix with the template id. Stable, but unreadable in exports | Default |

Risks:

- **Date cells.** With `setReadDataOnly(true)` a date-formatted cell arrives as a serial number (`46023`). XLSForm columns are text and dates are rare (`default` on a date question), and pyxform has the same blind spot. Not handled; noted in the README. Reading styles to detect them would cost the memory saving.
- **The orphan-text race** ([section 5](#5-sweep), layer 5) is closed only if every C4 owner mutation takes `TemplateLock::shared()`. C3 ships the lock and a test of the contract; C4 must add the architecture rule.
- **Retired modules accumulate.** Every form has a selection row for every template module, so a module that leaves the workbook stays retired for as long as any form exists. This follows "retire until unreferenced" and keeps the team's selection if the module returns, but an admin screen should hide retired modules (7a).
- **An abandoned revision** (the request dies between storing the file and `start()`) stays as a row with a file and no operation. Harmless and visible as `abandoned`; `DeleteTemplate` removes it. No sweeper is added for it.
- **Issue volume.** `context` is a JSON column rewritten by each checkpoint. At 500 issues it is about 100 KB, written three times per run. Raising `max_stored_issues` far beyond that should be measured.
- **`FakeOdkCentral` does not convert workbooks.** Every Central rejection in the C3 suites is injected, so the mapping of 400.15 and 400.16 bodies is unproven until C5 runs against a disposable Central. The documented shapes are in `tests/fixtures/central`.
- **Long transaction.** Step 6 holds the template row and the operation row for its whole length. At the measured size this is a few seconds; a workbook ten times larger should be measured before `max_rows` is raised.

### Schema fit

No column is missing. Where section 4 is carried by convention instead of a column:

| Section 4 says | Built schema | How C3 carries it |
| --- | --- | --- |
| "The operation records the outcome" of a revision | No link column either way | `odk_operations.context.revision_id`, set at start |
| Validation issues are kept | No issues table or column | `odk_operations.context.issues` |
| "Linking a future team attachment is a build precondition" | `source` is `NOT NULL` with no "unlinked" value | `file` with no stored file |
| "Block an ambiguous build until the collision is resolved" | No flag | Derived by `OwnerCollisions`; C4 must call it |
| "Report ambiguous renames" | No identifier in the workbook, no rename table | Reported only (question 1) |
| Module `label` | `NOT NULL`, no workbook source | The key (question 5) |
| "Mark affected forms" | `stale_since`, `stale_reason` hold one time and one reason | Earliest time and first reason are kept |
| "Retire absent modules until unreferenced" | `odk_form_modules.module_id` is `RESTRICT` and every form has a row per module | Retired modules persist while a form exists (risk above) |
| `filter_key` "the cascade filter value" | One string column | The rule of section 2.8 (question 2) |
| Default tables "for the root and repeats" | `(owner_key, name)` unique across templates | Generated unique names (question 17) |
