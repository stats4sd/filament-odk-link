<?php

/*
 * F11: zero is a value and blank is not. The table of section 2.3 of the C3 design, row by row.
 */

use PhpOffice\PhpSpreadsheet\RichText\RichText;
use Stats4sd\OdkLink\Core\Imports\Workbook\CellValue;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

it('turns a cell into a value', function (mixed $cell, ?string $expected) {
    expect(CellValue::normalise($cell))->toBe($expected);
})->with([
    'nothing' => [null, null],
    'an empty string' => ['', null],
    'only spaces' => ['   ', null],
    'only a no-break space' => ["\u{00A0}", null],
    'only a tab and a newline' => ["\t\n", null],
    'a string' => ['text', 'text'],
    'a string with outer whitespace' => ["  \u{00A0}two  words\u{00A0} ", 'two  words'],
    'an expression' => ['${age} > 18 and ${consent} = \'1\'', '${age} > 18 and ${consent} = \'1\''],
    'integer zero' => [0, '0'],
    'the string zero' => ['0', '0'],
    'a large integer' => [2026010101, '2026010101'],
    'a negative integer' => [-3, '-3'],
    'a float with no fraction' => [80.0, '80'],
    'float zero' => [0.0, '0'],
    'a large float with no fraction' => [2026010101.0, '2026010101'],
    'a float with a fraction' => [0.5, '0.5'],
    'a float that needs every digit' => [0.1 + 0.2, '0.30000000000000004'],
    'true' => [true, 'TRUE'],
    'false' => [false, 'FALSE'],
    'a formula' => ['=NOW()', '=NOW()'],
]);

it('reads rich text as its plain text', function () {
    $richText = new RichText;
    $richText->createText('Plain ');
    $richText->createTextRun('and bold');

    expect(CellValue::normalise($richText))->toBe('Plain and bold');
});

it('keeps zero, numbers and booleans apart from blank when read from a real workbook', function () {
    $path = WorkbookBuilder::small()
        ->survey([
            ['module' => 'people', 'type' => 'integer', 'name' => 'zero', 'default' => 0, 'repeat_count' => 0, 'bind::odk:length' => 80.0],
            ['module' => 'people', 'type' => 'decimal', 'name' => 'half', 'default' => 0.5, 'required' => true],
            ['module' => 'people', 'type' => 'text', 'name' => 'blank', 'default' => '   ', 'required' => false],
        ])
        ->path();

    $workbook = parseWorkbook($path);

    expect($workbook->surveyRow('zero')->columns['default'])->toBe('0')
        ->and($workbook->surveyRow('zero')->columns['repeat_count'])->toBe('0')
        ->and($workbook->surveyRow('zero')->extra)->toBe([['header' => 'bind::odk:length', 'value' => '80']])
        ->and($workbook->surveyRow('half')->columns['default'])->toBe('0.5')
        ->and($workbook->surveyRow('half')->columns['required'])->toBe('TRUE')
        ->and($workbook->surveyRow('blank')->columns['default'])->toBeNull()
        ->and($workbook->surveyRow('blank')->columns['required'])->toBe('FALSE');
});

it('reads the zero defaults and numeric cells of the template fixture as strings', function () {
    $workbook = parseWorkbook(workbookPath('template-v1.xlsx'));
    $defaults = [];

    foreach ($workbook->surveyRows() as [, $row]) {
        if ($row->columns['default'] !== null) {
            $defaults[$row->name] = $row->columns['default'];
        }
    }

    expect($defaults)->toBe(['hh_size' => '0', 'area' => '0', 'plot_trees' => '0', 'asset_count' => '0'])
        ->and($workbook->surveyRow('respondent_name')->extra)->toBe([['header' => 'bind::odk:length', 'value' => '80']])
        ->and($workbook->settings->values['version'])->toBe('2026010101');
});

it('reads numeric choice names as strings', function () {
    $names = array_map(fn ($choice) => $choice->name, parseWorkbook(workbookPath('template-v2.xlsx'))->choiceList('yn')->choices);

    expect($names)->toBe(['1', '0']);
});
