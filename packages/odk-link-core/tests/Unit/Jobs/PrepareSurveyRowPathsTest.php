<?php

/**
 * Restored in C3a against the workbook parser, which gives every row its path as it reads the sheet. The
 * fuller cases are in Imports/Workbook/WorkbookPathsTest.php.
 *
 * A path is now the enclosing chain without the row's own name (`/g1` for a row in `g1`, `''` at the top),
 * the form C2 stores in `odk_survey_rows.path`.
 */

use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedRepeat;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedSurveyRow;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedWorkbook;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

function parsedGroupAndRepeat(): ParsedWorkbook
{
    $rows = [['begin_group', 'g1'], ['text', 'q1'], ['end_group', 'eg'], ['begin_repeat', 'r1'], ['text', 'q2'], ['end_repeat', 'er']];

    return parseWorkbook(WorkbookBuilder::small()
        ->survey(array_map(fn (array $row) => ['module' => 'mod', 'type' => $row[0], 'name' => $row[1]], $rows))
        ->path());
}

/** @return array<int, ParsedSurveyRow>  By workbook row number: the closing rows have no authored name. */
function rowsBySheetRow(ParsedWorkbook $workbook): array
{
    return array_column(array_map(fn (array $row) => $row[1], $workbook->surveyRows()), null, 'sheetRow');
}

it('nests group children under the group path and unwinds at end_group', function () {
    $rows = rowsBySheetRow(parsedGroupAndRepeat());

    expect($rows[2]->path)->toBe('')
        ->and($rows[3]->path)->toBe('/g1')
        ->and($rows[4]->path)->toBe('')
        ->and($rows[4]->name)->toBe('__end:g1');
});

// Changed: the path inside a repeat keeps the repeat, and the repeat's own path is ParsedRepeat::$path.
it('keeps the repeat in the path inside it and records the path of the repeat', function () {
    $workbook = parsedGroupAndRepeat();
    $rows = rowsBySheetRow($workbook);

    expect($rows[5]->path)->toBe('')
        ->and($rows[6]->path)->toBe('/r1')
        ->and(array_map(fn (ParsedRepeat $repeat) => $repeat->path, $workbook->repeats))->toBe(['/r1']);
});

it('clears the repeat from the path after the repeat closes', function () {
    $rows = rowsBySheetRow(parsedGroupAndRepeat());

    expect($rows[7]->path)->toBe('')
        ->and($rows[7]->name)->toBe('__end:r1');
});
