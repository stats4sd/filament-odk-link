<?php

namespace Stats4sd\OdkLink\Core\Imports\Template;

use Illuminate\Database\Connection;
use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Exceptions\ImportRefused;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueCode;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedSurveyRow;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedWorkbook;
use Stats4sd\OdkLink\Core\Models\Template;
use stdClass;

/**
 * The data tables, mappings and variables a template's own structure needs: one table for the root and one
 * per repeat, and one variable per question that holds an answer.
 *
 * A mapping that exists is left exactly as it is, an administrator's override included. A table is never
 * shared between templates because two names happen to match: a taken name gets a numeric suffix. A
 * variable is retired, never deleted, when its question leaves.
 */
class DefaultDataStructures
{
    /** Row types that open or close structure, or show text: they hold no answer. */
    private const array WITHOUT_ANSWER = ['begin_group', 'end_group', 'begin_repeat', 'end_repeat', 'note'];

    private const int MAX_NAME_LENGTH = 255;

    private Connection $database;

    private string $now;

    private TemplateImportReport $report;

    /** @throws ImportRefused when a question would change the type of a variable another template also feeds */
    public function apply(Template $template, ParsedWorkbook $workbook, WrittenContent $written, TemplateImportReport $report): void
    {
        $this->database = $template->getConnection();
        $this->now = now()->format('Y-m-d H:i:s');
        $this->report = $report;

        $tableIds = $this->writeMappings($template, $workbook);
        $this->writeVariables($template, $workbook, $written, $tableIds);
    }

    /**
     * @return array<string, int> Path (`''` for the root) => data table id, for every path of the workbook.
     */
    private function writeMappings(Template $template, ParsedWorkbook $workbook): array
    {
        $mappings = $this->database->table('odk_data_mappings')
            ->where('template_id', $template->getKey())
            ->whereNull('owner_id')
            ->get(['id', 'path', 'data_table_id', 'is_override'])
            ->keyBy('path');

        $root = $this->rootName($template);
        $wanted = ['' => ['name' => $root, 'label' => $template->title]];

        foreach ($workbook->repeats as $repeat) {
            $wanted[$repeat->path] = ['name' => "{$root}_{$repeat->name}", 'label' => $repeat->label ?? $repeat->name];
        }

        $tableIds = [];
        $missing = [];

        foreach ($wanted as $path => $table) {
            $mapping = $mappings->get($path);

            if ($mapping === null) {
                $missing[(string) $path] = $table;

                continue;
            }

            $tableIds[(string) $path] = (int) $mapping->data_table_id;
        }

        if ($missing !== []) {
            $taken = $this->takenNames($template, $root);

            foreach ($missing as $path => $table) {
                $name = $this->freeName($table['name'], $taken);
                $taken[$name] = true;

                $tableIds[$path] = (int) $this->database->table('odk_data_tables')->insertGetId([
                    'owner_id' => $template->owner_id,
                    'name' => $name,
                    'label' => mb_substr((string) $table['label'], 0, self::MAX_NAME_LENGTH),
                    'created_at' => $this->now,
                    'updated_at' => $this->now,
                ]);

                $this->database->table('odk_data_mappings')->insert([
                    'template_id' => $template->getKey(),
                    'path' => $path,
                    'data_table_id' => $tableIds[$path],
                    'is_override' => false,
                    'created_at' => $this->now,
                    'updated_at' => $this->now,
                ]);
            }

            $this->report->count('tables_created', count($missing));
            $this->report->count('mappings_created', count($missing));
        }

        foreach ($mappings as $path => $mapping) {
            if (! isset($wanted[$path])) {
                $this->removeMapping($mapping);
            }
        }

        return $tableIds;
    }

    /**
     * The mapping of a repeat that left the workbook. A default one goes; an override is an administrator's
     * decision and is kept and reported. The table goes with a default mapping only when nothing else can
     * reach it: no other mapping and no record. A table with records always stays.
     */
    private function removeMapping(stdClass $mapping): void
    {
        $tableId = (int) $mapping->data_table_id;

        if ((bool) $mapping->is_override) {
            $this->report->add(IssueCode::MappingPathAbsent->issue(params: [
                'path' => (string) $mapping->path,
                'table' => (string) $this->database->table('odk_data_tables')->where('id', $tableId)->value('name'),
            ]));

            return;
        }

        $this->database->table('odk_data_mappings')->where('id', $mapping->id)->delete();
        $this->report->count('mappings_removed');

        $stillUsed = $this->database->table('odk_data_mappings')->where('data_table_id', $tableId)->exists()
            || $this->database->table('odk_records')->where('data_table_id', $tableId)->exists()
            || $this->database->table('odk_variables')->where('data_table_id', $tableId)->whereNotNull('owner_id')->exists();

        if ($stillUsed) {
            return;
        }

        $this->database->table('odk_variables')->where('data_table_id', $tableId)->whereNull('owner_id')->delete();
        $this->database->table('odk_data_tables')->where('id', $tableId)->delete();
        $this->report->count('tables_removed');
    }

    /**
     * @param  array<string, int>  $tableIds
     *
     * @throws ImportRefused
     */
    private function writeVariables(Template $template, ParsedWorkbook $workbook, WrittenContent $written, array $tableIds): void
    {
        $stored = [];

        foreach ($this->database->table('odk_variables')->whereIn('data_table_id', array_values($tableIds))->whereNull('owner_id')->get() as $variable) {
            $stored[(int) $variable->data_table_id][(string) $variable->name] = $variable;
        }

        $heldElsewhere = $this->questionsOfOtherTemplates($template, array_values($tableIds));
        $tableNames = null;
        $wanted = [];
        $inserts = [];
        $conflicts = [];
        $position = 0;

        foreach ($workbook->surveyRows() as [, $row]) {
            if ($row->isClosing || in_array($row->baseType, self::WITHOUT_ANSWER, true)) {
                continue;
            }

            $position++;
            $tableId = $tableIds[$this->pathOfTable($row, $tableIds)];
            $wanted[$tableId][$row->name] = true;

            $desired = [
                'label' => $this->label($row, $written->defaultLanguageTag),
                'type' => $row->baseType,
                'position' => $position,
                'choice_list_id' => $row->listName === null ? null : ($written->listIds[$row->listName] ?? null),
            ];

            $variable = $stored[$tableId][$row->name] ?? null;

            if ($variable === null) {
                $inserts[] = ['data_table_id' => $tableId, 'name' => $row->name, ...$desired, 'created_at' => $this->now, 'updated_at' => $this->now];

                continue;
            }

            $elsewhere = $heldElsewhere[$tableId][$row->name] ?? null;

            if ($elsewhere !== null && (string) $variable->type !== $row->baseType) {
                $tableNames ??= $this->database->table('odk_data_tables')->whereIn('id', array_values($tableIds))->pluck('name', 'id')->all();
                $conflicts[] = IssueCode::VariableTypeConflict->issue('survey', $row->sheetRow, params: [
                    'name' => $row->name,
                    'table' => (string) ($tableNames[$tableId] ?? ''),
                    'existing' => (string) $variable->type,
                    'incoming' => $row->baseType,
                ]);

                continue;
            }

            $changes = $this->variableChanges($variable, $desired);

            if ($changes !== []) {
                $this->database->table('odk_variables')->where('id', $variable->id)->update([...$changes, 'updated_at' => $this->now]);
                $this->report->count('variables_updated');
            }
        }

        if ($conflicts !== []) {
            foreach ($conflicts as $conflict) {
                $this->report->add($conflict);
            }

            throw ImportRefused::because($this->report->issues());
        }

        foreach (array_chunk($inserts, 500) as $chunk) {
            $this->database->table('odk_variables')->insert($chunk);
        }

        $this->report->count('variables_created', count($inserts));
        $this->retireVariables($stored, $wanted, $heldElsewhere);
    }

    /**
     * A variable whose question left is retired, unless another template that feeds the same table still has
     * a question of that name.
     *
     * @param  array<int, array<string, stdClass>>  $stored
     * @param  array<int, array<string, true>>  $wanted
     * @param  array<int, array<string, string>>  $heldElsewhere
     */
    private function retireVariables(array $stored, array $wanted, array $heldElsewhere): void
    {
        $retire = [];

        foreach ($stored as $tableId => $variables) {
            foreach ($variables as $name => $variable) {
                if ($variable->retired_at === null && ! isset($wanted[$tableId][$name]) && ! isset($heldElsewhere[$tableId][$name])) {
                    $retire[] = (int) $variable->id;
                }
            }
        }

        foreach (array_chunk($retire, 1000) as $ids) {
            $this->database->table('odk_variables')->whereIn('id', $ids)->update(['retired_at' => $this->now, 'updated_at' => $this->now]);
        }

        $this->report->count('variables_retired', count($retire));
    }

    /**
     * @param  array<string, int|string|null>  $desired
     * @return array<string, int|string|null>
     */
    private function variableChanges(stdClass $variable, array $desired): array
    {
        $changes = [];

        foreach ($desired as $column => $value) {
            $current = $variable->{$column};

            $same = match (true) {
                $current === null || $value === null => $current === $value,
                is_int($value) => (int) $current === $value,
                default => (string) $current === $value,
            };

            if (! $same) {
                $changes[$column] = $value;
            }
        }

        if ($variable->retired_at !== null) {
            $changes['retired_at'] = null;
        }

        return $changes;
    }

    /**
     * The live template questions of every other template that maps a path to one of these tables, by table
     * and name. Empty unless an administrator has pointed two templates at one table.
     *
     * @param  list<int>  $tableIds
     * @return array<int, array<string, string>> Table id => question name => its type.
     */
    private function questionsOfOtherTemplates(Template $template, array $tableIds): array
    {
        $shared = $this->database->table('odk_data_mappings')
            ->whereIn('data_table_id', $tableIds)
            ->where('template_id', '<>', $template->getKey())
            ->exists();

        if (! $shared) {
            return [];
        }

        $rows = $this->database->table('odk_data_mappings as dm')
            ->join('odk_modules as m', 'm.template_id', '=', 'dm.template_id')
            ->join('odk_module_variants as v', 'v.module_id', '=', 'm.id')
            ->join('odk_survey_rows as r', 'r.module_variant_id', '=', 'v.id')
            ->whereIn('dm.data_table_id', $tableIds)
            ->where('dm.template_id', '<>', $template->getKey())
            ->whereNull('m.owner_id')
            ->whereNull('v.owner_id')
            ->whereNull('r.retired_at')
            ->distinct()
            ->get(['dm.data_table_id', 'r.name', 'r.type']);

        $held = [];

        foreach ($rows as $row) {
            $held[(int) $row->data_table_id][(string) $row->name] = (string) $row->type;
        }

        return $held;
    }

    /**
     * The path of the mapping a question's answers go to: its nearest enclosing repeat, else the root.
     *
     * @param  array<string, int>  $tableIds
     */
    private function pathOfTable(ParsedSurveyRow $row, array $tableIds): string
    {
        $path = $row->path;

        while ($path !== '') {
            if (isset($tableIds[$path])) {
                return $path;
            }

            $path = (string) substr($path, 0, (int) strrpos($path, '/'));
        }

        return '';
    }

    private function label(ParsedSurveyRow $row, ?string $languageTag): ?string
    {
        $label = $languageTag === null ? null : $row->text(TextField::Label, $languageTag);

        return $label === null ? null : mb_substr($label, 0, 500);
    }

    /** The workbook's own form id when it has one, else the template's generated id. */
    private function rootName(Template $template): string
    {
        $formId = $template->settings['form_id'] ?? null;

        return is_string($formId) && $formId !== '' ? $formId : $template->central_form_id;
    }

    /**
     * The table names that start with the root name, among tables with the template's owner.
     *
     * @return array<string, true>
     */
    private function takenNames(Template $template, string $root): array
    {
        $names = $this->database->table('odk_data_tables')
            ->where('owner_key', $template->owner_id ?? 0)
            ->whereLike('name', addcslashes(mb_substr($root, 0, 200), '%_\\') . '%')
            ->pluck('name')
            ->all();

        return array_fill_keys(array_map(strval(...), $names), true);
    }

    /** @param  array<string, true>  $taken */
    private function freeName(string $name, array $taken): string
    {
        $name = mb_substr($name, 0, self::MAX_NAME_LENGTH - 8);
        $candidate = $name;

        for ($suffix = 2; isset($taken[$candidate]); $suffix++) {
            $candidate = "{$name}_{$suffix}";
        }

        return $candidate;
    }
}
