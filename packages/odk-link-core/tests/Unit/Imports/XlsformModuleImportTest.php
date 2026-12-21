<?php

/** Restored in C3a against the workbook parser. The fuller cases are in Workbook/ModuleAssignmentTest.php. */

use Stats4sd\OdkLink\Core\Imports\Workbook\IssueSeverity;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedModule;

// L65 changed the third expectation: a row with no module key is refused, where the old import put it in a
// generated "Unspecified Module".
it('parses the modules out of a real XLSForm fixture', function () {
    $path = workbookPath('fixtures:valid-form.xlsx');
    $keys = array_map(fn (ParsedModule $module) => $module->key, parseWorkbook($path)->modules);

    expect(array_values(array_filter($keys)))->toBe(['demographics', 'repeats'])
        ->and($keys)->not->toContain('Unspecified Module')
        ->and(workbookIssues($path)->codes(IssueSeverity::Error))->toBe(['module_missing']);
});
