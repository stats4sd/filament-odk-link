<?php

/*
 * L65, L15: a row belongs to the module its `module` cell names, and to no other. A row with no key and a
 * workbook with no `module` column are refused; no module is ever generated.
 *
 * Restores the cases of the old GetsModuleNamesPerRowTest, XlsformModuleImportTest and
 * XlsformTemplateModuleTypeImportTest.
 */

use Stats4sd\OdkLink\Core\Imports\Workbook\IssueSeverity;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedModule;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedSurveyRow;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

/** @param  list<array{0: ?string, 1: string}>  $rows  module and name. */
function moduleWorkbook(array $rows): string
{
    return WorkbookBuilder::small()
        ->survey(array_map(fn (array $row) => ['module' => $row[0], 'type' => 'text', 'name' => $row[1], 'label::English (en)' => 'Label'], $rows))
        ->path();
}

/** @return list<array{0: string, 1: int, 2: list<string>}> */
function modulesOf(string $path): array
{
    return array_map(
        fn (ParsedModule $module) => [$module->key, $module->position, array_map(fn (ParsedSurveyRow $row) => $row->name, $module->rows)],
        parseWorkbook($path)->modules,
    );
}

it('puts each row in the module its module cell names, in order of first appearance', function () {
    $path = moduleWorkbook([['intro', 'q1'], ['intro', 'q2'], ['demographics', 'q3'], ['Intro', 'q4']]);

    expect(modulesOf($path))->toBe([['intro', 1, ['q1', 'q2']], ['demographics', 2, ['q3']], ['Intro', 3, ['q4']]])
        ->and(workbookErrorCodes($path))->toBe([]);
});

it('trims the module key and numbers the rows of each module from one', function () {
    $module = parseWorkbook(moduleWorkbook([['other', 'q0'], ['  demographics ', 'q1'], ['demographics', 'q2']]))->module('demographics');

    expect($module->key)->toBe('demographics')
        ->and(array_map(fn (ParsedSurveyRow $row) => [$row->name, $row->position], $module->rows))->toBe([['q1', 1], ['q2', 2]]);
});

it('parses the modules of the valid-form fixture and refuses its row with no module', function () {
    $path = workbookPath('fixtures:valid-form.xlsx');
    $issues = workbookIssues($path);

    expect(modulesOf($path))->toBe([
        ['demographics', 1, ['full_name', 'age', 'consent']],
        ['', 2, ['intro_note']],
        ['repeats', 3, ['hh_member', 'member_name', '__end:hh_member']],
    ])
        ->and($issues->codes(IssueSeverity::Error))->toBe(['module_missing'])
        ->and(workbookIssue($issues, 'module_missing')->params)->toBe(['rows' => [5]]);
});

it('imports the multi-language fixture cleanly once French is installed', function () {
    $path = workbookPath('fixtures:multilang-form.xlsx');

    expect(workbookIssues($path)->all())->toBe([])
        ->and(modulesOf($path))->toBe([['demographics', 1, ['full_name', 'consent']]])
        ->and(workbookErrorCodes($path, ['en']))->toBe(['language_unknown']);
});

it('reports every row with no module key as one issue', function () {
    $issues = workbookIssues(workbookPath('malformed/missing-module-key.xlsx'));
    $issue = workbookIssue($issues, 'module_missing');

    expect($issue->params)->toBe(['rows' => [3, 4]])
        ->and($issue->row)->toBe(3)
        ->and($issues->codes(IssueSeverity::Error))->toBe(['module_missing']);
});

it('reports a workbook with no module column as a missing column, not as every row', function (string $file) {
    $path = workbookPath("assets:{$file}");
    $issues = workbookIssues($path);

    expect($issues->codes(IssueSeverity::Error))->toBe(['column_missing'])
        ->and(workbookIssue($issues, 'column_missing')->params)->toBe(['sheet' => 'survey', 'column' => 'module'])
        ->and(parseWorkbook($path)->modules)->toBe([]);
})->with(['odk-example-form-2.xlsx', 'odk-example-form-3.xlsx']);

it('reads the modules of the real workbooks that have a module column', function (string $file, array $modules) {
    $path = workbookPath("assets:{$file}");

    expect(array_column(modulesOf($path), 0))->toBe($modules)
        ->and(workbookErrorCodes($path))->toBe([]);
})->with([
    ['odk-example-form-1.xlsx', ['metadata', 'context', 'coffee', 'drinks', 'end']],
    ['Test Mini HOLPA Fieldwork Survey.xlsx', ['metadata_fieldwork', 'context_fieldwork', 'fieldwork', 'end_fieldwork']],
    ['Test Mini HOLPA Household Survey.xlsx', ['metadata', 'context', 'coffee', 'diet_quality', 'end']],
]);

it('refuses a module whose rows are in two separate runs', function () {
    $path = moduleWorkbook([['people', 'q1'], ['household', 'q2'], ['people', 'q3'], ['household', 'q4']]);
    $notContiguous = array_values(array_filter(workbookIssues($path)->all(), fn ($issue) => $issue->code === 'module_not_contiguous'));

    expect(array_map(fn ($issue) => $issue->params, $notContiguous))->toBe([
        ['module' => 'people', 'rows' => [2, 4]],
        ['module' => 'household', 'rows' => [3, 5]],
    ])
        ->and(workbookErrorCodes($path))->toBe(['module_not_contiguous']);
});

it('refuses a module key longer than the column that stores it', function () {
    $path = moduleWorkbook([[str_repeat('m', 101), 'q1']]);

    expect(workbookIssue(workbookIssues($path), 'value_too_long')->params)->toBe(['what' => 'module', 'value' => str_repeat('m', 60), 'limit' => 100])
        ->and(workbookErrorCodes(moduleWorkbook([[str_repeat('m', 100), 'q1']])))->toBe([]);
});
