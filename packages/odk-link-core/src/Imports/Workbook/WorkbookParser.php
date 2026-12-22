<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

use InvalidArgumentException;
use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Support\LanguageTag;

/**
 * Gives the cells of a workbook their meaning: modules, rows, paths, lists, choices, text by language,
 * attachment references and repeats. It decides nothing about whether the workbook is acceptable beyond
 * what it needs to read the columns; the rules over the content are the validator's.
 *
 * Pure: the one input from the database, the installed language tags, is passed in.
 */
final class WorkbookParser
{
    /** Matched header => the survey column it fills. */
    private const array SURVEY_ROLES = [
        'module' => 'module',
        'type' => 'type',
        'name' => 'name',
        'relevant' => 'relevant',
        'constraint' => 'constraint',
        'calculation' => 'calculation',
        'required' => 'required',
        'read_only' => 'read_only',
        'readonly' => 'read_only',
        'default' => 'default',
        'repeat_count' => 'repeat_count',
        'appearance' => 'appearance',
        'parameters' => 'parameters',
        'choice_filter' => 'choice_filter',
        'trigger' => 'trigger',
    ];

    private const array CHOICES_ROLES = ['list_name' => 'list_name', 'list name' => 'list_name', 'name' => 'name'];

    private const array REQUIRED_COLUMNS = ['survey' => ['type', 'name', 'module'], 'choices' => ['list_name', 'name']];

    /** Columns that are read and dropped: an admin setting decides these, not the workbook. */
    private const array IGNORED_COLUMNS = ['survey' => ['localisable_module'], 'choices' => ['localisable']];

    private const array TEXT_FIELDS = [
        'label' => TextField::Label,
        'hint' => TextField::Hint,
        'guidance_hint' => TextField::GuidanceHint,
        'constraint_message' => TextField::ConstraintMessage,
        'required_message' => TextField::RequiredMessage,
    ];

    private const array MEDIA_FIELDS = [
        'image' => TextField::Image,
        'audio' => TextField::Audio,
        'video' => TextField::Video,
        'big-image' => TextField::BigImage,
    ];

    private const array SETTINGS_KEYS = ['form_title', 'form_id', 'version', 'default_language', 'instance_name', 'style', 'public_key', 'submission_url', 'allow_choice_duplicates', 'name'];

    private const array LIST_TYPES = ['select_one', 'select_multiple', 'rank'];

    private const array FILE_TYPES = ['select_one_from_file', 'select_multiple_from_file'];

    private const array EXTERNAL_TYPES = ['csv-external' => 'csv', 'xml-external' => 'xml'];

    private IssueBag $issues;

    /** @var array<string, array{name: string, kind: string, referencedBy: list<string>}> */
    private array $attachments = [];

    /** @param  list<string>  $installedLanguageTags  Canonical tags from odk_languages. */
    public function parse(RawWorkbook $raw, array $installedLanguageTags): ParsedWorkbook
    {
        $this->issues = new IssueBag($raw->issues);
        $this->attachments = [];

        $survey = $raw->sheet('survey');

        if ($survey === null || $raw->isUnreadable()) {
            return new ParsedWorkbook(new ParsedSettings(false), [], [], [], [], [], $this->issues);
        }

        $choices = $raw->sheet('choices');
        $settingValues = $this->settingValues($raw->sheet('settings'));

        $surveyColumns = $this->columns($survey);
        $choicesColumns = $choices === null ? null : $this->columns($choices);

        [$languages, $defaultTag] = $this->resolveLanguages(
            $settingValues['default_language'] ?? null,
            $installedLanguageTags,
            $surveyColumns,
            $choicesColumns,
        );

        [$modules, $repeats, $listUses] = $this->surveyRows($survey, $surveyColumns, $defaultTag);
        $choiceLists = $choices === null || $choicesColumns === null ? [] : $this->choiceLists($choices, $choicesColumns, $listUses);

        return new ParsedWorkbook(
            settings: new ParsedSettings(
                sheetPresent: $raw->sheet('settings') !== null,
                values: $settingValues,
                defaultLanguageTag: $defaultTag,
                instanceName: $settingValues['instance_name'] ?? null,
            ),
            languages: $languages,
            modules: $modules,
            choiceLists: $choiceLists,
            attachments: array_map(
                fn (array $attachment): ParsedAttachmentReference => new ParsedAttachmentReference($attachment['name'], $attachment['referencedBy'], $attachment['kind']),
                array_values($this->attachments),
            ),
            repeats: $repeats,
            issues: $this->issues,
        );
    }

    /**
     * Every non-blank cell of row 2 of the settings sheet.
     *
     * @return array<string, string>
     */
    private function settingValues(?RawSheet $sheet): array
    {
        if ($sheet === null) {
            $this->issues->add(IssueCode::SettingsSheetMissing->issue());

            return [];
        }

        $row = array_find($sheet->rows, fn (RawRow $row): bool => $row->number === 2);
        $values = [];
        $formulaCells = [];

        foreach ($sheet->headers as $header) {
            $value = $row?->cells[$header->column] ?? null;

            if ($value === null) {
                continue;
            }

            $key = in_array($header->matched, self::SETTINGS_KEYS, true) ? $header->matched : $header->original;
            $values[$key] ??= $value;

            // The platform generates versions, so a formula there is expected and never calculated.
            if ($key !== 'version' && in_array($header->column, $row->formulas, true)) {
                $formulaCells[] = "{$header->letter}2";
            }
        }

        if ($formulaCells !== []) {
            $this->issues->add(IssueCode::FormulaCell->issue('settings', 2, params: ['sheet' => 'settings', 'cells' => $formulaCells]));
        }

        return $values;
    }

    /**
     * What each column of a survey or choices sheet is, with the column-level issues.
     *
     * @return array{
     *     roles: array<string, int>,
     *     texts: array<int, array{header: RawHeader, field: TextField, language: ?string, tag: ?string}>,
     *     extra: array<int, string>,
     *     content: list<int>,
     * }
     */
    private function columns(RawSheet $sheet): array
    {
        $knownRoles = $sheet->name === 'survey' ? self::SURVEY_ROLES : self::CHOICES_ROLES;
        $roles = [];
        $texts = [];
        $extra = [];
        $content = [];
        $headed = [];
        $seen = [];

        foreach ($sheet->headers as $header) {
            $headed[$header->column] = $header;

            if (in_array($header->matched, self::IGNORED_COLUMNS[$sheet->name], true)) {
                $this->issues->add(IssueCode::ColumnIgnored->issue($sheet->name, 1, $header->original, ['sheet' => $sheet->name, 'column' => $header->original]));

                continue;
            }

            $text = self::textHeader($header->original);

            if ($text !== null) {
                $texts[$header->column] = ['header' => $header, 'field' => $text[0], 'language' => $text[1], 'tag' => null];
                $content[] = $header->column;

                continue;
            }

            $role = $knownRoles[$header->matched] ?? null;
            $identity = $role ?? "extra:{$header->matched}";
            $seen[$identity][] = $header;

            if (count($seen[$identity]) > 1) {
                continue;
            }

            if ($role !== 'module') {
                $content[] = $header->column;
            }

            if ($role !== null) {
                $roles[$role] = $header->column;

                continue;
            }

            $extra[$header->column] = $header->original;
        }

        foreach ($seen as $headers) {
            if (count($headers) > 1) {
                $this->issues->add(IssueCode::ColumnDuplicate->issue($sheet->name, 1, $headers[0]->original, [
                    'sheet' => $sheet->name,
                    'column' => $headers[0]->original,
                    'columns' => array_map(fn (RawHeader $header): string => $header->letter, $headers),
                ]));
            }
        }

        foreach (self::REQUIRED_COLUMNS[$sheet->name] as $required) {
            if (! isset($roles[$required]) && ($sheet->name === 'survey' || $sheet->rows !== [])) {
                $this->issues->add(IssueCode::ColumnMissing->issue($sheet->name, 1, $required, ['sheet' => $sheet->name, 'column' => $required]));
            }
        }

        $this->reportCells($sheet, $headed);

        return ['roles' => $roles, 'texts' => $texts, 'extra' => $extra, 'content' => $content];
    }

    /**
     * Data under a blank header, and formula cells.
     *
     * @param  array<int, RawHeader>  $headed
     */
    private function reportCells(RawSheet $sheet, array $headed): void
    {
        $withoutHeader = [];
        $formulaCells = [];

        foreach ($sheet->rows as $row) {
            foreach (array_keys($row->cells) as $column) {
                if (! isset($headed[$column])) {
                    $withoutHeader[$column] ??= $row->number;
                }
            }

            foreach ($row->formulas as $column) {
                if (isset($headed[$column])) {
                    $formulaCells[] = "{$headed[$column]->letter}{$row->number}";
                }
            }
        }

        if ($withoutHeader !== []) {
            ksort($withoutHeader);

            $this->issues->add(IssueCode::ColumnWithoutHeader->issue($sheet->name, min($withoutHeader), params: [
                'sheet' => $sheet->name,
                'columns' => array_map(self::columnLetter(...), array_keys($withoutHeader)),
            ]));
        }

        if ($formulaCells !== []) {
            $this->issues->add(IssueCode::FormulaCell->issue($sheet->name, params: ['sheet' => $sheet->name, 'cells' => $formulaCells]));
        }
    }

    /**
     * `<field>` or `<field>::<language>`, the field optionally written `media::<kind>`.
     *
     * @return array{0: TextField, 1: ?string}|null The field and the language as typed; null for any other header.
     */
    private static function textHeader(string $header): ?array
    {
        $parts = array_map(CellValue::trim(...), explode('::', $header));
        $first = mb_strtolower($parts[0]);

        if ($first === 'media' && isset($parts[1], self::MEDIA_FIELDS[mb_strtolower($parts[1])])) {
            $field = self::MEDIA_FIELDS[mb_strtolower($parts[1])];
            $rest = array_slice($parts, 2);
        } elseif (isset(self::TEXT_FIELDS[$first]) || isset(self::MEDIA_FIELDS[$first])) {
            $field = self::TEXT_FIELDS[$first] ?? self::MEDIA_FIELDS[$first];
            $rest = array_slice($parts, 1);
        } else {
            return null;
        }

        return [$field, $rest === [] ? null : implode('::', $rest)];
    }

    /**
     * `<name> (<tag>)`: the tag is the text inside the last pair of parentheses.
     *
     * @return array{name: string, tag: string}|null
     */
    private static function language(string $language): ?array
    {
        if (preg_match('/^(.*)\(([^()]*)\)$/us', CellValue::trim($language), $found) !== 1) {
            return null;
        }

        try {
            return ['name' => CellValue::trim($found[1]), 'tag' => LanguageTag::canonical($found[2])];
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Gives every text column its language tag, or leaves it null when the column cannot be used.
     *
     * @param  list<string>  $installedTags
     * @param  array{texts: array<int, array{header: RawHeader, field: TextField, language: ?string, tag: ?string}>}  $surveyColumns
     * @param  array{texts: array<int, array{header: RawHeader, field: TextField, language: ?string, tag: ?string}>}|null  $choicesColumns
     * @return array{0: list<WorkbookLanguage>, 1: ?string} The usable languages and the default language tag.
     */
    private function resolveLanguages(?string $defaultLanguage, array $installedTags, array &$surveyColumns, ?array &$choicesColumns): array
    {
        $installed = array_flip(array_map(strtolower(...), $installedTags));
        $default = $defaultLanguage === null ? null : self::language($defaultLanguage);
        $defaultIsMalformed = $defaultLanguage !== null && $default === null;

        /** @var array<string, array{header: string, name: string, columns: list<string>}> $found */
        $found = [];
        $unspecified = [];
        $sheets = ['survey' => &$surveyColumns];

        if ($choicesColumns !== null) {
            $sheets['choices'] = &$choicesColumns;
        }

        foreach ($sheets as $sheetName => &$columns) {
            foreach ($columns['texts'] as &$column) {
                $place = "{$sheetName}: {$column['header']->original}";

                if ($column['language'] === null) {
                    if ($default === null) {
                        // A malformed default language is reported once, as itself.
                        if (! $defaultIsMalformed) {
                            $unspecified[] = $place;
                        }

                        continue;
                    }

                    $language = ['header' => (string) $defaultLanguage, ...$default];
                } else {
                    $parsed = self::language($column['language']);

                    if ($parsed === null) {
                        $this->issues->add(IssueCode::LanguageHeaderMalformed->issue($sheetName, 1, $column['header']->original, ['column' => $column['header']->original]));

                        continue;
                    }

                    $language = ['header' => $column['language'], ...$parsed];
                }

                $found[$language['tag']] ??= ['header' => $language['header'], 'name' => $language['name'], 'columns' => []];
                $found[$language['tag']]['columns'][] = $place;
                $column['tag'] = $language['tag'];
            }

            unset($column);
        }

        unset($columns);

        if ($unspecified !== []) {
            $this->issues->add(IssueCode::LanguageUnspecified->issue(params: ['columns' => $unspecified]));
        }

        $languages = [];

        foreach ($found as $tag => $language) {
            if (isset($installed[strtolower($tag)])) {
                $languages[] = new WorkbookLanguage($language['header'], $tag, $language['name']);

                continue;
            }

            $this->issues->add(IssueCode::LanguageUnknown->issue(params: ['language' => $language['name'], 'tag' => $tag, 'columns' => $language['columns']]));
        }

        foreach ($sheets as $sheetName => &$columns) {
            $this->dropUnusableTextColumns($sheetName, $columns, $installed);
        }

        unset($columns);

        if ($defaultIsMalformed || ($default !== null && ! isset($found[$default['tag']]))) {
            $this->issues->add(IssueCode::DefaultLanguageUnknown->issue('settings', 2, 'default_language', ['value' => $defaultLanguage]));

            return [$languages, null];
        }

        return [$languages, $default !== null && isset($installed[strtolower($default['tag'])]) ? $default['tag'] : null];
    }

    /**
     * Clears the tag of a column in a language that is not installed, and of the second column of one
     * field and language.
     *
     * @param  array{texts: array<int, array{header: RawHeader, field: TextField, language: ?string, tag: ?string}>}  $columns
     * @param  array<string, int>  $installed
     */
    private function dropUnusableTextColumns(string $sheetName, array &$columns, array $installed): void
    {
        $texts = $columns['texts'];
        $byFieldAndTag = [];

        foreach ($texts as $index => $column) {
            if ($column['tag'] === null) {
                continue;
            }

            if (! isset($installed[strtolower($column['tag'])])) {
                $texts[$index] = [...$column, 'tag' => null];

                continue;
            }

            $byFieldAndTag["{$column['field']->value}|{$column['tag']}"][] = $index;
        }

        foreach ($byFieldAndTag as $indexes) {
            if (count($indexes) < 2) {
                continue;
            }

            $first = $texts[$indexes[0]];

            $this->issues->add(IssueCode::DuplicateTextColumn->issue($sheetName, 1, $first['header']->original, [
                'field' => $first['field']->value,
                'tag' => $first['tag'],
                'columns' => array_map(fn (int $index): string => $texts[$index]['header']->original, $indexes),
            ]));

            foreach (array_slice($indexes, 1) as $index) {
                $texts[$index] = [...$texts[$index], 'tag' => null];
            }
        }

        $columns['texts'] = $texts;
    }

    /**
     * @param  array{roles: array<string, int>, texts: array<int, array{header: RawHeader, field: TextField, language: ?string, tag: ?string}>, extra: array<int, string>, content: list<int>}  $columns
     * @return array{0: list<ParsedModule>, 1: list<ParsedRepeat>, 2: array<string, list<string>>} Modules, repeats, and the `choice_filter` expressions of the rows that use each list.
     */
    private function surveyRows(RawSheet $sheet, array $columns, ?string $defaultTag): array
    {
        $roles = $columns['roles'];

        // Without these three columns no row can be placed: the missing column is the one thing to report.
        if (! isset($roles['type'], $roles['name'], $roles['module'])) {
            return [[], [], []];
        }

        /** @var array<string, list<ParsedSurveyRow>> $rowsByModule */
        $rowsByModule = [];
        $repeats = [];
        $listUses = [];

        /** @var list<array{name: string, path: string}> $open */
        $open = [];

        foreach ($sheet->rows as $raw) {
            if (! self::hasContent($raw, $columns['content'])) {
                continue;
            }

            $moduleKey = $raw->cells[$roles['module']] ?? '';
            $type = $raw->cells[$roles['type']] ?? '';
            $name = $raw->cells[$roles['name']] ?? '';
            [$baseType, $arguments] = self::typeParts($type);
            $isClosing = in_array($baseType, ['end_group', 'end_repeat'], true);
            $path = self::pathOf($open);

            if ($isClosing) {
                $opener = array_pop($open);
                $name = ParsedSurveyRow::CLOSING_PREFIX . ($opener['name'] ?? '');
                $path = $opener['path'] ?? $path;
            }

            $texts = $isClosing ? [] : $this->texts($raw, $columns['texts']);
            $listName = in_array($baseType, self::LIST_TYPES, true) ? ($arguments[0] ?? null) : null;
            $attachmentName = match (true) {
                in_array($baseType, self::FILE_TYPES, true) => $arguments[0] ?? null,
                isset(self::EXTERNAL_TYPES[$baseType]) && $name !== '' => "{$name}." . self::EXTERNAL_TYPES[$baseType],
                default => null,
            };

            $row = new ParsedSurveyRow(
                sheetRow: $raw->number,
                name: $name,
                type: $type,
                baseType: $baseType,
                isClosing: $isClosing,
                position: count($rowsByModule[$moduleKey] ?? []) + 1,
                path: $path,
                listName: $listName,
                attachmentName: $attachmentName,
                columns: array_combine(
                    ParsedSurveyRow::COLUMNS,
                    array_map(fn (string $column): ?string => isset($roles[$column]) ? ($raw->cells[$roles[$column]] ?? null) : null, ParsedSurveyRow::COLUMNS),
                ),
                extra: self::extra($raw, $columns['extra']),
                texts: $texts,
            );

            $rowsByModule[$moduleKey][] = $row;

            if ($listName !== null) {
                $listUses[$listName][] = (string) $row->columns['choice_filter'];
            }

            if ($attachmentName !== null) {
                $this->reference($attachmentName, isset(self::EXTERNAL_TYPES[$baseType]) ? ParsedAttachmentReference::EXTERNAL : ParsedAttachmentReference::SELECT_FROM_FILE, $name);
            }

            foreach ($texts as $text) {
                if (in_array($text->field, self::MEDIA_FIELDS, true)) {
                    $this->reference($text->text, ParsedAttachmentReference::MEDIA, $name);
                }
            }

            if ($row->isOpener()) {
                $open[] = ['name' => $name, 'path' => $path];

                if ($baseType === 'begin_repeat') {
                    $repeats[] = new ParsedRepeat("{$path}/{$name}", $name, $moduleKey, $defaultTag === null ? null : $row->text(TextField::Label, $defaultTag));
                }
            }
        }

        $modules = [];

        foreach ($rowsByModule as $key => $rows) {
            $modules[] = new ParsedModule((string) $key, count($modules) + 1, $rows);
        }

        return [$modules, $repeats, $listUses];
    }

    /**
     * @param  array{roles: array<string, int>, texts: array<int, array{header: RawHeader, field: TextField, language: ?string, tag: ?string}>, extra: array<int, string>, content: list<int>}  $columns
     * @param  array<string, list<string>>  $listUses
     * @return list<ParsedChoiceList>
     */
    private function choiceLists(RawSheet $sheet, array $columns, array $listUses): array
    {
        $roles = $columns['roles'];

        if (! isset($roles['list_name'], $roles['name'])) {
            return [];
        }

        /** @var array<string, list<array{row: RawRow, name: string}>> $rowsByList */
        $rowsByList = [];

        foreach ($sheet->rows as $raw) {
            if (self::hasContent($raw, $columns['content'])) {
                $rowsByList[$raw->cells[$roles['list_name']] ?? ''][] = ['row' => $raw, 'name' => $raw->cells[$roles['name']] ?? ''];
            }
        }

        $lists = [];

        foreach ($rowsByList as $listName => $rows) {
            $listName = (string) $listName;
            $extraFields = array_values(array_filter(
                $columns['extra'],
                fn (int $column): bool => array_any($rows, fn (array $choice): bool => isset($choice['row']->cells[$column])),
                ARRAY_FILTER_USE_KEY,
            ));
            $filterColumns = array_filter(
                $columns['extra'],
                fn (string $header, int $column): bool => in_array($header, $extraFields, true) && self::isFilterField($header, $listUses[$listName] ?? []),
                ARRAY_FILTER_USE_BOTH,
            );
            $choices = [];

            foreach ($rows as $choice) {
                $texts = $this->texts($choice['row'], $columns['texts']);

                foreach ($texts as $text) {
                    if (in_array($text->field, self::MEDIA_FIELDS, true)) {
                        $this->reference($text->text, ParsedAttachmentReference::MEDIA, "{$listName}/{$choice['name']}");
                    }
                }

                $choices[] = new ParsedChoice(
                    sheetRow: $choice['row']->number,
                    name: $choice['name'],
                    filterKey: self::filterKey($choice['row'], array_keys($filterColumns)),
                    position: count($choices) + 1,
                    extra: self::extra($choice['row'], $columns['extra']),
                    texts: $texts,
                );
            }

            $lists[] = new ParsedChoiceList($listName, $extraFields, array_values($filterColumns), $choices, isset($listUses[$listName]));
        }

        return $lists;
    }

    /**
     * The base type and the words after it. `begin group` and `begin_group` are one type.
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function typeParts(string $type): array
    {
        $words = preg_split('/\s+/', $type, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $first = strtolower($words[0] ?? '');
        $second = strtolower($words[1] ?? '');

        if (in_array($first, ['begin', 'end'], true) && in_array($second, ['group', 'repeat'], true)) {
            return ["{$first}_{$second}", array_slice($words, 2)];
        }

        return [$first, array_slice($words, 1)];
    }

    /** @param  list<array{name: string, path: string}>  $open */
    private static function pathOf(array $open): string
    {
        return $open === [] ? '' : '/' . implode('/', array_column($open, 'name'));
    }

    /** @param  list<int>  $contentColumns */
    private static function hasContent(RawRow $row, array $contentColumns): bool
    {
        return array_any($contentColumns, fn (int $column): bool => isset($row->cells[$column]));
    }

    /**
     * @param  array<int, array{header: RawHeader, field: TextField, language: ?string, tag: ?string}>  $textColumns
     * @return list<ParsedText>
     */
    private function texts(RawRow $row, array $textColumns): array
    {
        $texts = [];

        foreach ($textColumns as $column => $text) {
            if ($text['tag'] !== null && isset($row->cells[$column])) {
                $texts[] = new ParsedText($text['field'], $text['tag'], $row->cells[$column]);
            }
        }

        return $texts;
    }

    /**
     * @param  array<int, string>  $extraColumns
     * @return list<array{header: string, value: string}>
     */
    private static function extra(RawRow $row, array $extraColumns): array
    {
        $extra = [];

        foreach ($extraColumns as $column => $header) {
            if (isset($row->cells[$column])) {
                $extra[] = ['header' => $header, 'value' => $row->cells[$column]];
            }
        }

        return $extra;
    }

    /**
     * True when the header occurs as a whole word, outside `${…}`, in one of the expressions.
     *
     * @param  list<string>  $choiceFilters
     */
    private static function isFilterField(string $header, array $choiceFilters): bool
    {
        $pattern = '/(?<![A-Za-z0-9_.\-])' . preg_quote($header, '/') . '(?![A-Za-z0-9_.\-])/u';

        return array_any(
            $choiceFilters,
            fn (string $expression): bool => preg_match($pattern, (string) preg_replace('/\$\{[^}]*\}/', ' ', $expression)) === 1,
        );
    }

    /** @param  list<int>  $filterColumns */
    private static function filterKey(RawRow $row, array $filterColumns): string
    {
        $values = array_map(fn (int $column): string => $row->cells[$column] ?? '', $filterColumns);

        return array_filter($values, fn (string $value): bool => $value !== '') === [] ? '' : implode('|', $values);
    }

    private function reference(string $file, string $kind, string $referencedBy): void
    {
        $this->attachments[$file] ??= ['name' => $file, 'kind' => $kind, 'referencedBy' => []];

        if (! in_array($referencedBy, $this->attachments[$file]['referencedBy'], true)) {
            $this->attachments[$file]['referencedBy'][] = $referencedBy;
        }
    }

    private static function columnLetter(int $column): string
    {
        $letter = '';

        while ($column > 0) {
            $remainder = ($column - 1) % 26;
            $letter = chr(65 + $remainder) . $letter;
            $column = intdiv($column - $remainder - 1, 26);
        }

        return $letter;
    }
}
