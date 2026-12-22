<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use PhpOffice\PhpSpreadsheet\Exception;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Stats4sd\OdkLink\Core\Models\OdkLink\Xlsform;
use Stats4sd\OdkLink\Core\Services\UpdateXlsformTitleInFile;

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

it('rejects a workbook without a settings sheet', function () {
    arrangeTitleInFile($this);
    $spreadsheet = IOFactory::load($this->filePath);
    $spreadsheet->removeSheetByIndex($spreadsheet->getIndex($spreadsheet->getSheetByName('settings')));
    IOFactory::createWriter($spreadsheet, 'Xlsx')->save($this->filePath);

    UpdateXlsformTitleInFile::process(new Xlsform(['title' => 'X']), $this->filePath);
})->throws(Exception::class, 'The file requires a "settings" worksheet.')->skip(restoreIn('C3', 'L27', 'UpdateXlsformTitleInFile was removed; settings-sheet validation moves to the import'));
