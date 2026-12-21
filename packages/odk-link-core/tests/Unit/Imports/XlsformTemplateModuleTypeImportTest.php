<?php

/** Restored in C3a against the workbook parser. The stored module is the import's (C3b, FirstImportTest). */

use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedModule;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

// The workbook carries nothing about a module but its key: the label starts as the key when it is stored.
it('maps a row to a module using the module column', function () {
    $path = WorkbookBuilder::small()->survey([['module' => 'demographics', 'type' => 'text', 'name' => 'q1']])->path();
    $modules = parseWorkbook($path)->modules;

    expect($modules)->toHaveCount(1)
        ->and($modules[0])->toBeInstanceOf(ParsedModule::class)
        ->and($modules[0]->key)->toBe('demographics')
        ->and($modules[0]->position)->toBe(1);
});
