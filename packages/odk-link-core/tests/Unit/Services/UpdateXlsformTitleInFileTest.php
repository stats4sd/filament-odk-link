<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use PhpOffice\PhpSpreadsheet\IOFactory;
use Stats4sd\OdkLink\Core\Models\OdkLink\Xlsform;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Services\UpdateXlsformTitleInFile;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

function arrangeTitleInFile(object $test): void
{
    $test->filePath = tempnam(sys_get_temp_dir(), 'xlsform') . '.xlsx';

    copy(__DIR__ . '/../../fixtures/valid-form.xlsx', $test->filePath);
}

afterEach(function () {
    if (isset($this->filePath)) {
        @unlink($this->filePath);
    }
});

function readSettingsSheet(string $filePath): array
{
    $rows = IOFactory::load($filePath)->getSheetByName('settings')->toArray();

    return array_combine($rows[0], $rows[1]);
}

it('writes the form title and a slug form_id into the settings sheet', function () {
    arrangeTitleInFile($this);
    UpdateXlsformTitleInFile::process(new Xlsform(['title' => 'Renamed Survey']), $this->filePath);

    $settings = readSettingsSheet($this->filePath);

    expect($settings['form_title'])->toBe('Renamed Survey')
        ->and($settings['form_id'])->toBe('renamed-survey')
        ->and($settings['version'])->toBe('1');
})->skip(restoreIn('C6', 'L28, U28', 'UpdateXlsformTitleInFile was removed; keep the title assertion and drop the slug form_id half (U28)'));

it('keeps the deployed odk_id as the form_id', function () {
    arrangeTitleInFile($this);
    $xlsform = new Xlsform(['title' => 'Renamed Survey']);
    $xlsform->odk_id = 'existing-odk-id';

    UpdateXlsformTitleInFile::process($xlsform, $this->filePath);

    expect(readSettingsSheet($this->filePath)['form_id'])->toBe('existing-odk-id');
})->skip(restoreIn('C6', 'L27, L28, L29', 'UpdateXlsformTitleInFile was removed; settings come from the stored Central form id'));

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
