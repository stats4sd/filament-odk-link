<?php

/**
 * Restored in C3a against the workbook parser. The fuller cases are in Workbook/WorkbookParserSurveyTest.php
 * and Workbook/WorkbookStructureTest.php; the stored half is the import's (C3b, FirstImportTest).
 */

use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedSurveyRow;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

/** @param  list<array<string, mixed>>  $rows  Each is given the module `demographics`. */
function parsedSurveyRows(array $rows): array
{
    $path = WorkbookBuilder::small()->survey(array_map(fn (array $row) => ['module' => 'demographics', ...$row], $rows))->path();

    return parseWorkbook($path)->module('demographics')->rows ?? [];
}

it('maps the core XLSForm spec columns onto a survey row', function () {
    $row = parsedSurveyRows([[
        'type' => 'text',
        'name' => 'full_name',
        'relevant' => '${age} > 18',
        'appearance' => 'multiline',
        'label::English (en)' => 'Your name',
    ]])[0];

    expect($row)->toBeInstanceOf(ParsedSurveyRow::class)
        ->and($row->name)->toBe('full_name')
        ->and($row->type)->toBe('text')
        ->and($row->columns['relevant'])->toBe('${age} > 18')
        ->and($row->columns['appearance'])->toBe('multiline')
        ->and($row->sheetRow)->toBe(2)
        ->and($row->position)->toBe(1);
});

// F11 changed the example: `read_only` is now a column of its own, so a column the platform does not know
// stands in for it.
it('bundles non-spec, non-translatable columns into extra', function () {
    $row = parsedSurveyRows([[
        'type' => 'text',
        'name' => 'q',
        'label::English (en)' => 'Q',
        'read_only' => 'yes',
        'bind::odk:length' => 'yes',
    ]])[0];

    expect($row->extra)->toBe([['header' => 'bind::odk:length', 'value' => 'yes']]);
});

it('links the choice list for select_one questions', function () {
    $row = parsedSurveyRows([['type' => 'select_one yn', 'name' => 'consent']])[0];

    expect($row->listName)->toBe('yn');
});

// F28 changed this: a closing row is named after its opener, and no name is ever made from a row number.
it('names a closing row after its opener, never from the type and row number', function () {
    $rows = parsedSurveyRows([
        ['type' => 'begin_group', 'name' => 'person'],
        ['type' => 'text', 'name' => 'full_name'],
        ['type' => 'end_group', 'name' => ''],
    ]);

    expect($rows[2]->name)->toBe('__end:person')
        ->and($rows[2]->name)->not->toBe('end_group_4');
});

it('treats a row with no name and no type as empty', function () {
    $rows = parsedSurveyRows([
        ['type' => '', 'name' => ''],
        ['type' => 'text', 'name' => 'q'],
    ]);

    expect(array_map(fn (ParsedSurveyRow $row) => $row->name, $rows))->toBe(['q']);
});
