<?php

/*
 * F28: nothing in a workbook is identified by its position. A closing row is named after the group or
 * repeat it closes; any other row with no name is refused, never given a generated one.
 */

use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedSurveyRow;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

/** @param  list<array{0: ?string, 1: ?string, 2?: string}>  $rows  type, name and optionally the module (default `m`). */
function structureWorkbook(array $rows): string
{
    return WorkbookBuilder::small()
        ->survey(array_map(fn (array $row) => ['module' => $row[2] ?? 'm', 'type' => $row[0], 'name' => $row[1], 'label::English (en)' => 'Label'], $rows))
        ->path();
}

it('names a closing row after the group or repeat it closes', function () {
    $path = structureWorkbook([
        ['begin_group', 'outer'],
        ['begin repeat', 'inner'],
        ['text', 'q'],
        ['end repeat', null],
        ['end_group', 'a typed name is ignored'],
    ]);

    $rows = parseWorkbook($path)->module('m')->rows;

    expect(array_map(fn (ParsedSurveyRow $row) => [$row->name, $row->baseType, $row->isClosing, $row->position], $rows))->toBe([
        ['outer', 'begin_group', false, 1],
        ['inner', 'begin_repeat', false, 2],
        ['q', 'text', false, 3],
        ['__end:inner', 'end_repeat', true, 4],
        ['__end:outer', 'end_group', true, 5],
    ])
        ->and($rows[4]->type)->toBe('end_group')
        ->and($rows[3]->texts)->toBe([])
        ->and(workbookErrorCodes($path))->toBe([]);
});

it('names the closing rows of the template fixture, which are unique because names are', function () {
    $closing = [];

    foreach (parseWorkbook(workbookPath('template-v1.xlsx'))->surveyRows() as [$module, $row]) {
        if ($row->isClosing) {
            $closing[] = [$module, $row->name, $row->sheetRow];
        }
    }

    expect($closing)->toBe([
        ['household', '__end:hh_group', 12],
        ['crops', '__end:plot_rep', 20],
        ['crops', '__end:crop_rep', 21],
        ['livelihoods', '__end:asset_rep', 27],
    ]);
});

it('refuses a row with a type and no name instead of generating one', function () {
    $path = structureWorkbook([['text', 'first'], ['integer', null], ['note', '  ']]);
    $issue = workbookIssue(workbookIssues($path), 'name_missing');

    expect($issue->params)->toBe(['rows' => [3, 4]])
        ->and($issue->row)->toBe(3)
        ->and(workbookErrorCodes($path))->toBe(['name_missing'])
        ->and(array_map(fn (ParsedSurveyRow $row) => $row->name, parseWorkbook($path)->module('m')->rows))->toBe(['first', '', '']);
});

it('refuses a row with a name and no type', function () {
    $path = structureWorkbook([['text', 'first'], [null, 'second']]);

    expect(workbookIssue(workbookIssues($path), 'type_missing')->params)->toBe(['rows' => [3]])
        ->and(workbookErrorCodes($path))->toBe(['type_missing']);
});

it('keeps the name and module of a trailing note when rows are added above it', function () {
    $before = parseWorkbook(workbookPath('template-v1.xlsx'));
    $after = parseWorkbook(workbookPath('template-v2.xlsx'));
    $place = function ($workbook) {
        foreach ($workbook->surveyRows() as [$module, $row]) {
            if ($row->name === 'end_note') {
                return [$module, $row->name, $row->position];
            }
        }
    };

    expect($place($before))->toBe(['closing', 'end_note', 2])
        ->and($place($after))->toBe(['closing', 'end_note', 2])
        ->and($before->surveyRow('end_note')->sheetRow)->not->toBe($after->surveyRow('end_note')->sheetRow)
        ->and(array_map(fn ($module) => $module->key, $after->modules))->toBe(['household', 'assets', 'crops', 'livelihoods', 'closing']);
});

it('reports a group or repeat that is never closed', function () {
    $path = structureWorkbook([['begin_group', 'outer'], ['begin_repeat', 'inner'], ['text', 'q'], ['end_repeat', null]]);
    $issue = workbookIssue(workbookIssues($path), 'unclosed_begin');

    expect($issue->params)->toBe(['name' => 'outer', 'type' => 'begin_group'])
        ->and($issue->row)->toBe(2)
        ->and(workbookErrorCodes($path))->toBe(['unclosed_begin']);
});

it('reports an end with nothing open, and still names the row', function () {
    $path = structureWorkbook([['text', 'q'], ['end_group', null]]);
    $issue = workbookIssue(workbookIssues($path), 'unbalanced_end');

    expect($issue->params)->toBe(['type' => 'end_group'])
        ->and($issue->row)->toBe(3)
        ->and(workbookErrorCodes($path))->toBe(['unbalanced_end'])
        ->and(parseWorkbook($path)->module('m')->rows[1]->name)->toBe('__end:');
});

it('reports an end of the wrong kind', function () {
    $path = structureWorkbook([['begin_repeat', 'members'], ['text', 'q'], ['end_group', null]]);
    $issue = workbookIssue(workbookIssues($path), 'mismatched_end');

    expect($issue->params)->toBe(['expected' => 'end_repeat', 'found' => 'end_group', 'name' => 'members'])
        ->and(workbookErrorCodes($path))->toBe(['mismatched_end']);
});

it('reports a group opened in one module and closed in another', function () {
    $path = structureWorkbook([['begin_group', 'outer', 'first'], ['text', 'q', 'first'], ['text', 'r', 'second'], ['end_group', null, 'second']]);
    $issue = workbookIssue(workbookIssues($path), 'structure_crosses_module');

    expect($issue->params)->toBe(['name' => 'outer', 'rows' => [2, 5]])
        ->and(workbookErrorCodes($path))->toBe(['structure_crosses_module']);
});

it('reports a group of the template that an edit left crossing a module', function () {
    // Row 12 closes `hh_group`. Moving it to the next module leaves the group open across the boundary.
    $path = WorkbookEditor::open(workbookPath('template-v1.xlsx'))->set('survey', 'module', 12, 'crops')->save();

    expect(workbookErrorCodes($path))->toBe(['structure_crosses_module']);
});

it('refuses a name ODK would not accept and never rewrites it', function (string $name) {
    $path = structureWorkbook([['text', $name]]);

    expect(workbookIssue(workbookIssues($path), 'name_invalid')->params)->toBe(['name' => $name])
        ->and(workbookErrorCodes($path))->toBe(['name_invalid'])
        ->and(parseWorkbook($path)->module('m')->rows[0]->name)->toBe($name);
})->with(['a space' => ['full name'], 'a leading digit' => ['1st'], 'a colon' => ['__end:x'], 'a slash' => ['a/b'], 'an accent' => ['prénom']]);

it('accepts the names ODK accepts', function (string $name) {
    expect(workbookErrorCodes(structureWorkbook([['text', $name]])))->toBe([]);
})->with(['_private', 'Q1', 'a.b-c_d', 'x']);

it('reports a duplicated name once with every row, groups included and case kept apart', function () {
    $path = structureWorkbook([['begin_group', 'age'], ['integer', 'age'], ['end_group', null], ['text', 'Age'], ['text', 'age']]);
    $issue = workbookIssue(workbookIssues($path), 'duplicate_question_name');

    expect($issue->params)->toBe(['name' => 'age', 'rows' => [2, 3, 6]])
        ->and(workbookErrorCodes($path))->toBe(['duplicate_question_name']);
});
