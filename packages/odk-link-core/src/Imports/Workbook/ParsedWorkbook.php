<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

final readonly class ParsedWorkbook
{
    /**
     * @param  list<WorkbookLanguage>  $languages  In order of first appearance: survey columns, then choices columns.
     * @param  list<ParsedModule>  $modules  In order of first appearance in the survey sheet.
     * @param  list<ParsedChoiceList>  $choiceLists  In order of first appearance in the choices sheet.
     * @param  list<ParsedAttachmentReference>  $attachments
     * @param  list<ParsedRepeat>  $repeats  Outermost first.
     * @param  IssueBag  $issues  What the reader and the parser found. The validator's issues are its own return value.
     */
    public function __construct(
        public ParsedSettings $settings,
        public array $languages,
        public array $modules,
        public array $choiceLists,
        public array $attachments,
        public array $repeats,
        public IssueBag $issues,
    ) {}

    /**
     * Every survey row in workbook order, each with the key of its module.
     *
     * @return list<array{0: string, 1: ParsedSurveyRow}>
     */
    public function surveyRows(): array
    {
        $rows = [];

        foreach ($this->modules as $module) {
            foreach ($module->rows as $row) {
                $rows[] = [$module->key, $row];
            }
        }

        usort($rows, fn (array $a, array $b): int => $a[1]->sheetRow <=> $b[1]->sheetRow);

        return $rows;
    }

    public function module(string $key): ?ParsedModule
    {
        return array_find($this->modules, fn (ParsedModule $module): bool => $module->key === $key);
    }

    public function choiceList(string $listName): ?ParsedChoiceList
    {
        return array_find($this->choiceLists, fn (ParsedChoiceList $list): bool => $list->listName === $listName);
    }

    public function surveyRow(string $name): ?ParsedSurveyRow
    {
        foreach ($this->modules as $module) {
            foreach ($module->rows as $row) {
                if ($row->name === $name) {
                    return $row;
                }
            }
        }

        return null;
    }
}
