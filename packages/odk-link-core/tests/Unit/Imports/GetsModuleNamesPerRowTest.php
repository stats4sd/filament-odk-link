<?php

/** Restored in C3a against the workbook parser. The fuller cases are in Workbook/ModuleAssignmentTest.php. */

use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedSurveyRow;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

it('resolves the module by the row module column when present', function () {
    $path = WorkbookBuilder::small()
        ->survey([
            ['module' => 'demographics', 'type' => 'text', 'name' => 'q0'],
            ['module' => 'intro', 'type' => 'text', 'name' => 'q1'],
        ])
        ->path();

    $intro = parseWorkbook($path)->module('intro');

    expect($intro->position)->toBe(2)
        ->and(array_map(fn (ParsedSurveyRow $row) => $row->name, $intro->rows))->toBe(['q1']);
});
