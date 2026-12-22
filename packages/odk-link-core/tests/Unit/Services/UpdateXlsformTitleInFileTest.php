<?php

/*
 * What is left of the tests of the removed `UpdateXlsformTitleInFile`. Its two settings cases (the form's
 * title, and the stored Central form id as `form_id` whatever the title says) moved in C6 to
 * `Unit/Forms/Build/XlsformWriterTest`, "writes the stored Central form id and the form's title, never a
 * slug of the title".
 */

use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

// L27, changed in C3: a workbook with no settings sheet is not rejected. It imports with a warning and the
// template keeps the settings it had. The other settings cases are in Unit/Imports/Template/SettingsTest.php.
it('imports a workbook without a settings sheet and keeps the stored settings', function () {
    prepareImports();
    $template = Template::factory()->create();
    importWorkbook($template, WorkbookBuilder::small()->path());
    $settings = $template->refresh()->settings;

    $operation = importWorkbook($template, WorkbookBuilder::small()->withoutSheet('settings')->path());

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and(importIssues($operation, 'settings_sheet_missing'))->toHaveCount(1)
        ->and($settings)->not->toBe([])
        ->and($template->refresh()->settings)->toBe($settings);
});
