<?php

/*
 * C5 design, section 4.2 (L89, P24): what is sent to ODK Central to be checked is a copy of the workbook whose
 * settings name the template's check form. The stored revision is never altered, and no copy outlives the check.
 */

use PhpOffice\PhpSpreadsheet\IOFactory;
use Stats4sd\OdkLink\Core\Central\CheckCopy;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

/** @return array<string, list<list<mixed>>> every sheet's cells, by sheet name */
function sheetsOf(string $path): array
{
    $workbook = IOFactory::createReader('Xlsx')->load($path);
    $sheets = [];

    foreach ($workbook->getAllSheets() as $sheet) {
        $sheets[$sheet->getTitle()] = $sheet->toArray(null, false, false);
    }

    $workbook->disconnectWorksheets();

    return $sheets;
}

/** @return array<string, mixed> the settings row, by heading as pyxform reads it: trimmed, in lower case */
function settingsOf(string $path): array
{
    [$headings, $values] = [...sheetsOf($path)['settings'], [], []];

    return array_filter(array_combine(array_map(fn ($heading) => mb_strtolower(trim((string) $heading)), $headings), array_pad($values, count($headings), null)), fn ($value) => $value !== null);
}

afterEach(function () {
    foreach ($this->copies ?? [] as $copy) {
        @unlink($copy);
    }
});

it('names the check form and the version "check" and keeps the survey and choices as they are', function () {
    $original = workbookPath('template-v1.xlsx');

    $this->copies[] = $copy = CheckCopy::make($original, 'tpl-0f4c2f6e-check');

    $before = sheetsOf($original);
    $after = sheetsOf($copy);

    expect(settingsOf($copy))->toMatchArray(['form_id' => 'tpl-0f4c2f6e-check', 'version' => 'check'])
        ->and(array_diff_key(settingsOf($copy), ['form_id' => 0, 'version' => 0]))->toBe(array_diff_key(settingsOf($original), ['form_id' => 0, 'version' => 0]))
        ->and($after['survey'])->toBe($before['survey'])
        ->and($after['choices'])->toBe($before['choices'])
        ->and(array_keys($after))->toBe(array_keys($before));
});

it('leaves the workbook it was given byte for byte as it was', function () {
    $original = WorkbookEditor::open(workbookPath('template-v1.xlsx'))->save();
    $before = hash_file('sha256', $original);

    $this->copies[] = $copy = CheckCopy::make($original, 'tpl-check');

    expect(hash_file('sha256', $original))->toBe($before)
        ->and($copy)->not->toBe($original)
        ->and(dirname($copy))->toBe(sys_get_temp_dir());
});

it('adds the settings a workbook does not have', function (Closure $workbook) {
    $this->copies[] = $copy = CheckCopy::make($workbook(), 'tpl-check');

    expect(settingsOf($copy))->toMatchArray(['form_id' => 'tpl-check', 'version' => 'check']);
})->with([
    'no settings sheet' => [fn () => WorkbookBuilder::small()->withoutSheet('settings')->path()],
    'an empty settings sheet' => [fn () => WorkbookBuilder::small()->sheet('settings', [])->path()],
    'a settings sheet with no form_id or version' => [fn () => WorkbookBuilder::small()->sheet('settings', [['form_title'], ['Synthetic Survey']])->path()],
    'headings in another letter case' => [fn () => WorkbookBuilder::small()->sheet('settings', [['Form_ID', ' Version '], ['synthetic_survey', '2026010101']])->path()],
]);

it('writes the form id as text, whatever it looks like', function () {
    $this->copies[] = $copy = CheckCopy::make(workbookPath('template-v1.xlsx'), '0012345');

    expect(settingsOf($copy)['form_id'])->toBe('0012345');
});
