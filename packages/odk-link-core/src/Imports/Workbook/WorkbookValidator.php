<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

use Stats4sd\OdkLink\Core\Enums\TextField;

/**
 * The rules over a parsed workbook that need nothing but the workbook. Every issue is collected: a run
 * never stops at the first one. One issue per subject, with every affected row in `rows`.
 */
final class WorkbookValidator
{
    public const int MAX_NAME_LENGTH = 255;

    public const int MAX_PATH_LENGTH = 500;

    public const int MAX_MODULE_KEY_LENGTH = 100;

    public const int MAX_LIST_NAME_LENGTH = 255;

    public const int MAX_CHOICE_NAME_LENGTH = 255;

    public const int MAX_FILTER_KEY_LENGTH = 255;

    private const string NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_.\-]*$/D';

    private const array LIST_TYPES = ['select_one', 'select_multiple', 'rank'];

    private const array FILE_TYPES = ['select_one_from_file', 'select_multiple_from_file'];

    /** Types that show nothing to the respondent, so need no label. */
    private const array UNLABELLED_TYPES = [
        'calculate', 'hidden', 'start', 'end', 'today', 'deviceid', 'phonenumber', 'username', 'email', 'audit',
        'simserial', 'subscriberid', 'start-geopoint', 'background-audio', 'background-geopoint', 'csv-external', 'xml-external',
    ];

    private const int NAMES_LISTED = 20;

    private IssueBag $issues;

    public function validate(ParsedWorkbook $workbook): IssueBag
    {
        $this->issues = new IssueBag;
        $rows = $workbook->surveyRows();

        $this->modules($rows);
        $this->structure($rows);
        $this->questions($rows, $workbook);
        $this->choices($workbook);
        $this->labels($rows, $workbook);

        return $this->issues;
    }

    /** @param  list<array{0: string, 1: ParsedSurveyRow}>  $rows */
    private function modules(array $rows): void
    {
        $missing = [];
        $runs = [];
        $previous = null;

        foreach ($rows as [$module, $row]) {
            // A row with no key is reported as that. It does not also split the module around it.
            if ($module === '') {
                $missing[] = $row->sheetRow;

                continue;
            }

            if ($module !== $previous) {
                $runs[$module][] = $row->sheetRow;
            }

            $previous = $module;
        }

        if ($missing !== []) {
            $this->issues->add(IssueCode::ModuleMissing->issue('survey', $missing[0], 'module', ['rows' => $missing]));
        }

        foreach ($runs as $module => $starts) {
            $module = (string) $module;

            if (count($starts) > 1) {
                $this->issues->add(IssueCode::ModuleNotContiguous->issue('survey', $starts[1], 'module', ['module' => $module, 'rows' => $starts]));
            }

            if (mb_strlen($module) > self::MAX_MODULE_KEY_LENGTH) {
                $this->tooLong('survey', $starts[0], 'module', $module, self::MAX_MODULE_KEY_LENGTH);
            }
        }
    }

    /**
     * Groups and repeats: each opened one is closed, by its own kind, in the module that opened it.
     *
     * @param  list<array{0: string, 1: ParsedSurveyRow}>  $rows
     */
    private function structure(array $rows): void
    {
        /** @var list<array{module: string, row: ParsedSurveyRow}> $open */
        $open = [];

        foreach ($rows as [$module, $row]) {
            if ($row->isOpener()) {
                $open[] = ['module' => $module, 'row' => $row];

                continue;
            }

            if (! $row->isClosing) {
                continue;
            }

            $opener = array_pop($open);

            if ($opener === null) {
                $this->issues->add(IssueCode::UnbalancedEnd->issue('survey', $row->sheetRow, 'type', ['type' => $row->baseType]));

                continue;
            }

            $expected = str_replace('begin_', 'end_', $opener['row']->baseType);

            if ($row->baseType !== $expected) {
                $this->issues->add(IssueCode::MismatchedEnd->issue('survey', $row->sheetRow, 'type', [
                    'expected' => $expected,
                    'found' => $row->baseType,
                    'name' => $opener['row']->name,
                ]));
            }

            if ($opener['module'] !== $module && $opener['module'] !== '' && $module !== '') {
                $this->issues->add(IssueCode::StructureCrossesModule->issue('survey', $opener['row']->sheetRow, 'module', [
                    'name' => $opener['row']->name,
                    'rows' => [$opener['row']->sheetRow, $row->sheetRow],
                ]));
            }
        }

        foreach ($open as $opener) {
            $this->issues->add(IssueCode::UnclosedBegin->issue('survey', $opener['row']->sheetRow, 'type', [
                'name' => $opener['row']->name,
                'type' => $opener['row']->baseType,
            ]));
        }
    }

    /** @param  list<array{0: string, 1: ParsedSurveyRow}>  $rows */
    private function questions(array $rows, ParsedWorkbook $workbook): void
    {
        $withoutType = [];
        $withoutName = [];
        $rowsByName = [];
        $choicesAreUnreadable = $workbook->issues->has(IssueCode::ColumnMissing, 'choices');

        foreach ($rows as [, $row]) {
            if ($row->isClosing) {
                continue;
            }

            if ($row->type === '') {
                $withoutType[] = $row->sheetRow;
            }

            if ($row->name === '') {
                $withoutName[] = $row->sheetRow;
            } else {
                $rowsByName[$row->name][] = $row->sheetRow;
                $this->name($row);
            }

            $arguments = $row->typeArguments();

            if (in_array($row->baseType, self::LIST_TYPES, true)) {
                if (strtolower((string) end($arguments)) === 'or_other') {
                    $this->issues->add(IssueCode::OrOtherUnsupported->issue('survey', $row->sheetRow, 'type', ['name' => $row->name]));
                }

                if ($row->listName === null) {
                    $this->issues->add(IssueCode::SelectWithoutList->issue('survey', $row->sheetRow, 'type', ['name' => $row->name]));
                } elseif (! $choicesAreUnreadable && $workbook->choiceList($row->listName) === null) {
                    $this->issues->add(IssueCode::ChoiceListMissing->issue('survey', $row->sheetRow, 'type', ['name' => $row->name, 'list' => $row->listName]));
                }
            }

            if (in_array($row->baseType, self::FILE_TYPES, true) && $row->attachmentName === null) {
                $this->issues->add(IssueCode::FileNameMissing->issue('survey', $row->sheetRow, 'type', ['name' => $row->name]));
            }
        }

        if ($withoutType !== []) {
            $this->issues->add(IssueCode::TypeMissing->issue('survey', $withoutType[0], 'type', ['rows' => $withoutType]));
        }

        if ($withoutName !== []) {
            $this->issues->add(IssueCode::NameMissing->issue('survey', $withoutName[0], 'name', ['rows' => $withoutName]));
        }

        foreach ($rowsByName as $name => $sheetRows) {
            if (count($sheetRows) > 1) {
                $this->issues->add(IssueCode::DuplicateQuestionName->issue('survey', $sheetRows[1], 'name', ['name' => (string) $name, 'rows' => $sheetRows]));
            }
        }
    }

    /** A name is never rewritten: one that ODK would not accept is refused. */
    private function name(ParsedSurveyRow $row): void
    {
        if (preg_match(self::NAME_PATTERN, $row->name) !== 1) {
            $this->issues->add(IssueCode::NameInvalid->issue('survey', $row->sheetRow, 'name', ['name' => $row->name]));

            return;
        }

        if (mb_strlen($row->name) > self::MAX_NAME_LENGTH) {
            $this->tooLong('survey', $row->sheetRow, 'name', $row->name, self::MAX_NAME_LENGTH);
        }

        // An opener is part of the path of the rows inside it, so its own full path is the longest.
        $path = $row->isOpener() ? "{$row->path}/{$row->name}" : $row->path;

        if (mb_strlen($path) > self::MAX_PATH_LENGTH) {
            $this->tooLong('survey', $row->sheetRow, 'path', $path, self::MAX_PATH_LENGTH);
        }
    }

    private function choices(ParsedWorkbook $workbook): void
    {
        foreach ($workbook->choiceLists as $list) {
            $sheetRows = array_map(fn (ParsedChoice $choice): int => $choice->sheetRow, $list->choices);

            if ($list->listName === '') {
                $this->issues->add(IssueCode::ChoiceListNameMissing->issue('choices', $sheetRows[0], 'list_name', ['rows' => $sheetRows]));

                continue;
            }

            if (mb_strlen($list->listName) > self::MAX_LIST_NAME_LENGTH) {
                $this->tooLong('choices', $sheetRows[0], 'list_name', $list->listName, self::MAX_LIST_NAME_LENGTH);
            }

            // With no survey row read, nothing could use a list: the missing column is the thing to report.
            if (! $list->used && $workbook->modules !== []) {
                $this->issues->add(IssueCode::UnusedChoiceList->issue('choices', $sheetRows[0], 'list_name', ['list' => $list->listName, 'rows' => $sheetRows]));
            }

            $this->choicesOf($list);
        }
    }

    private function choicesOf(ParsedChoiceList $list): void
    {
        $withoutName = [];
        $rowsByIdentity = [];

        foreach ($list->choices as $choice) {
            if ($choice->name === '') {
                $withoutName[] = $choice->sheetRow;

                continue;
            }

            $rowsByIdentity["{$choice->name}\0{$choice->filterKey}"][] = $choice;

            if (mb_strlen($choice->name) > self::MAX_CHOICE_NAME_LENGTH) {
                $this->tooLong('choices', $choice->sheetRow, 'choice', $choice->name, self::MAX_CHOICE_NAME_LENGTH);
            }

            if (mb_strlen($choice->filterKey) > self::MAX_FILTER_KEY_LENGTH) {
                $this->tooLong('choices', $choice->sheetRow, 'filter_key', $choice->filterKey, self::MAX_FILTER_KEY_LENGTH);
            }

            if (! array_any($choice->texts, fn (ParsedText $text): bool => $text->field === TextField::Label)) {
                $this->issues->add(IssueCode::ChoiceLabelMissing->issue('choices', $choice->sheetRow, params: ['list' => $list->listName, 'name' => $choice->name]));
            }
        }

        if ($withoutName !== []) {
            $this->issues->add(IssueCode::ChoiceNameMissing->issue('choices', $withoutName[0], 'name', ['list' => $list->listName, 'rows' => $withoutName]));
        }

        foreach ($rowsByIdentity as $choices) {
            if (count($choices) > 1) {
                $this->issues->add(IssueCode::DuplicateChoice->issue('choices', $choices[1]->sheetRow, 'name', [
                    'list' => $list->listName,
                    'name' => $choices[0]->name,
                    'filter' => $choices[0]->filterKey,
                    'rows' => array_map(fn (ParsedChoice $choice): int => $choice->sheetRow, $choices),
                ]));
            }
        }
    }

    /**
     * Warnings only: ODK Central refuses a question that is blank in every language, and a build refuses a
     * missing required label. The import reports early without repeating either rule.
     *
     * @param  list<array{0: string, 1: ParsedSurveyRow}>  $rows
     */
    private function labels(array $rows, ParsedWorkbook $workbook): void
    {
        /** @var array<string, list<string>> $labelTags  Item => the languages it has a label in. */
        $labelTags = [];

        foreach ($rows as [, $row]) {
            if ($row->isStructure() || $row->name === '' || in_array($row->baseType, self::UNLABELLED_TYPES, true)) {
                continue;
            }

            if (! array_any($row->texts, fn (ParsedText $text): bool => in_array($text->field, [TextField::Label, TextField::Hint], true))) {
                $this->issues->add(IssueCode::LabelMissing->issue('survey', $row->sheetRow, params: ['name' => $row->name]));

                continue;
            }

            $labelTags[$row->name] = self::labelTags($row->texts);
        }

        foreach ($workbook->choiceLists as $list) {
            foreach ($list->choices as $choice) {
                if ($list->listName !== '' && $choice->name !== '') {
                    $labelTags["{$list->listName}/{$choice->name}"] = self::labelTags($choice->texts);
                }
            }
        }

        foreach ($workbook->languages as $language) {
            $names = array_keys(array_filter($labelTags, fn (array $tags): bool => $tags !== [] && ! in_array($language->tag, $tags, true)));

            if ($names !== []) {
                $this->issues->add(IssueCode::LabelMissingInLanguage->issue(params: [
                    'tag' => $language->tag,
                    'count' => count($names),
                    'names' => array_map(strval(...), array_slice($names, 0, self::NAMES_LISTED)),
                ]));
            }
        }
    }

    /**
     * @param  list<ParsedText>  $texts
     * @return list<string>
     */
    private static function labelTags(array $texts): array
    {
        $tags = [];

        foreach ($texts as $text) {
            if ($text->field === TextField::Label) {
                $tags[] = $text->languageTag;
            }
        }

        return $tags;
    }

    private function tooLong(string $sheet, int $row, string $what, string $value, int $limit): void
    {
        $this->issues->add(IssueCode::ValueTooLong->issue($sheet, $row, params: [
            'what' => $what,
            'value' => mb_substr($value, 0, 60),
            'limit' => $limit,
        ]));
    }
}
