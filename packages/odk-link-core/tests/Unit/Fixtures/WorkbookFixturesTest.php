<?php

/*
 * Guards the synthetic workbooks under tests/fixtures against drifting from what
 * tests/fixtures/README.md says they contain. It reads the files only; nothing is imported.
 */

use PhpOffice\PhpSpreadsheet\IOFactory;
use Stats4sd\OdkLink\Core\Tests\Support\Central\UploadedXlsform;

const TEMPLATE_SURVEY_COLUMNS = [
    'module', 'type', 'name',
    'label::English (en)', 'label::French (fr)', 'label::French - Senegal (fr-SN)',
    'hint::English (en)', 'hint::French (fr)', 'hint::French - Senegal (fr-SN)',
    'required', 'relevant', 'appearance', 'calculation', 'constraint',
    'constraint_message::English (en)', 'constraint_message::French (fr)', 'constraint_message::French - Senegal (fr-SN)',
    'choice_filter', 'repeat_count', 'default',
    'media::image::English (en)', 'media::image::French (fr)', 'media::image::French - Senegal (fr-SN)',
    'parameters', 'bind::odk:length',
];

const TEMPLATE_CHOICES_COLUMNS = ['list_name', 'name', 'label::English (en)', 'label::French (fr)', 'label::French - Senegal (fr-SN)', 'region'];

const SMALL_SURVEY_COLUMNS = ['module', 'type', 'name', 'label::English (en)', 'required'];

const SMALL_CHOICES_COLUMNS = ['list_name', 'name', 'label::English (en)'];

/**
 * Every sheet of a fixture workbook as rows keyed by heading, cells as strings ('' when blank).
 *
 * @return array<string, array<int, array<string, string>>>
 */
function fixtureSheets(string $file): array
{
    $reader = IOFactory::createReader('Xlsx');
    $reader->setReadDataOnly(true);
    $workbook = $reader->load(__DIR__ . "/../../fixtures/{$file}");
    $sheets = [];

    foreach ($workbook->getSheetNames() as $sheetName) {
        $table = $workbook->getSheetByName($sheetName)->toArray(null, false, false, false);
        $headings = array_map(strval(...), array_shift($table));

        $sheets[$sheetName] = array_map(
            fn (array $cells) => array_combine($headings, array_map(fn (mixed $cell) => (string) ($cell ?? ''), $cells)),
            $table,
        );
    }

    $workbook->disconnectWorksheets();

    return $sheets;
}

/** @return array<int, string> the values of one column, blanks left out */
function fixtureColumn(array $rows, string $column): array
{
    return array_values(array_filter(array_column($rows, $column), fn (string $value) => $value !== ''));
}

it('has the sheets and columns the README lists', function (string $file, array $surveyColumns, array $choicesColumns) {
    $sheets = fixtureSheets($file);

    expect(array_keys($sheets))->toBe(['survey', 'choices', 'settings'])
        ->and(array_keys($sheets['survey'][0]))->toBe($surveyColumns)
        ->and(array_keys($sheets['choices'][0]))->toBe($choicesColumns)
        ->and($sheets['settings'][0])->toHaveKeys(['form_title', 'form_id', 'version', 'default_language']);
})->with([
    'template, revision 1' => ['workbooks/template-v1.xlsx', TEMPLATE_SURVEY_COLUMNS, TEMPLATE_CHOICES_COLUMNS],
    'template, revision 2' => ['workbooks/template-v2.xlsx', TEMPLATE_SURVEY_COLUMNS, TEMPLATE_CHOICES_COLUMNS],
    'duplicate question names' => ['workbooks/malformed/duplicate-question-names.xlsx', SMALL_SURVEY_COLUMNS, SMALL_CHOICES_COLUMNS],
    'unbalanced group' => ['workbooks/malformed/unbalanced-group.xlsx', SMALL_SURVEY_COLUMNS, SMALL_CHOICES_COLUMNS],
    'unbalanced repeat' => ['workbooks/malformed/unbalanced-repeat.xlsx', SMALL_SURVEY_COLUMNS, SMALL_CHOICES_COLUMNS],
    'missing choice list' => ['workbooks/malformed/missing-choice-list.xlsx', SMALL_SURVEY_COLUMNS, SMALL_CHOICES_COLUMNS],
    'duplicate choices' => ['workbooks/malformed/duplicate-choices.xlsx', SMALL_SURVEY_COLUMNS, SMALL_CHOICES_COLUMNS],
    'or_other' => ['workbooks/malformed/or-other.xlsx', SMALL_SURVEY_COLUMNS, SMALL_CHOICES_COLUMNS],
    'missing module key' => ['workbooks/malformed/missing-module-key.xlsx', SMALL_SURVEY_COLUMNS, SMALL_CHOICES_COLUMNS],
    'unused choice list' => ['workbooks/warnings/unused-choice-list.xlsx', SMALL_SURVEY_COLUMNS, SMALL_CHOICES_COLUMNS],
    'unknown language' => [
        'workbooks/malformed/unknown-language.xlsx',
        ['module', 'type', 'name', 'label::Zzzish (zz-ZZ)', 'required'],
        ['list_name', 'name', 'label::Zzzish (zz-ZZ)'],
    ],
]);

it('names a module on every survey row of both template revisions, closing rows included', function (string $file, array $modules) {
    $survey = fixtureSheets($file)['survey'];

    expect(fixtureColumn($survey, 'module'))->toHaveCount(count($survey))
        ->and(array_values(array_unique(array_column($survey, 'module'))))->toBe($modules)
        ->and(fixtureColumn($survey, 'label::French - Senegal (fr-SN)'))->not->toBeEmpty();
})->with([
    'revision 1' => ['workbooks/template-v1.xlsx', ['household', 'crops', 'livelihoods', 'closing']],
    'revision 2' => ['workbooks/template-v2.xlsx', ['household', 'assets', 'crops', 'livelihoods', 'closing']],
]);

it('changes between the template revisions exactly what the README says', function () {
    $first = fixtureSheets('workbooks/template-v1.xlsx');
    $second = fixtureSheets('workbooks/template-v2.xlsx');

    $questions = fn (array $sheets) => fixtureColumn($sheets['survey'], 'name');
    $choices = fn (array $sheets) => array_map(fn (array $choice) => "{$choice['list_name']}/{$choice['name']}", $sheets['choices']);

    expect(array_values(array_diff($questions($first), $questions($second))))->toBe(['n_children', 'asset_rep', 'asset_name', 'asset_count'])
        ->and(array_values(array_diff($questions($second), $questions($first))))->toBe(['n_under5', 'owns_livestock', 'livestock_count'])
        ->and(array_values(array_diff($choices($first), $choices($second))))->toBe(['crop_use/feed', 'income_src/wage'])
        ->and(array_values(array_diff($choices($second), $choices($first))))->toBe(['income_src/salary', 'yn/1', 'yn/0'])
        ->and([$first['settings'][0]['version'], $second['settings'][0]['version']])->toBe(['2026010101', '2026020202'])
        ->and($first['settings'][0]['form_id'])->toBe($second['settings'][0]['form_id']);
});

it('covers filters, nested repeats, attachments and zero values in the template', function () {
    $sheets = fixtureSheets('workbooks/template-v1.xlsx');
    $survey = collect($sheets['survey'])->keyBy('name');
    $types = array_column($sheets['survey'], 'type');
    $paths = array_column(UploadedXlsform::fromBytes(workbookFixture('template-v1.xlsx'))->fields, 'path');

    expect($survey['district']['choice_filter'])->toBe('region=${region}')
        ->and(array_keys($types, 'begin_repeat'))->toHaveCount(3)
        ->and($paths)->toContain('/crop_rep/plot_rep/plot_name', '/asset_rep/asset_count', '/hh_group/location')
        ->and($survey['village']['type'])->toBe('select_one_from_file villages.csv')
        ->and($survey['farm']['type'])->toBe('select_one_from_file farms.csv')
        ->and($survey['livelihoods_note']['media::image::French (fr)'])->toBe('logo.png')
        ->and($survey['hh_size']['default'])->toBe('0')
        ->and($survey['hh_size']['constraint_message::French - Senegal (fr-SN)'])->not->toBe('')
        ->and(collect($sheets['choices'])->where('list_name', 'district')->where('name', 'central')->pluck('region')->all())->toBe(['north', 'south'])
        ->and(is_file(__DIR__ . '/../../fixtures/workbooks/attachments/villages.csv'))->toBeTrue()
        ->and(getimagesize(__DIR__ . '/../../fixtures/workbooks/attachments/logo.png'))->toMatchArray([0 => 1, 1 => 1, 'mime' => 'image/png'])
        ->and(is_file(__DIR__ . '/../../fixtures/workbooks/attachments/farms.csv'))->toBeFalse();
});

it('puts exactly the named problem in each malformed workbook', function () {
    $survey = fn (string $name) => fixtureSheets("workbooks/malformed/{$name}.xlsx")['survey'];
    $choices = fn (string $name) => fixtureSheets("workbooks/malformed/{$name}.xlsx")['choices'];
    $count = fn (array $rows, string $column, string $value) => count(array_keys(array_column($rows, $column), $value, true));

    expect($count($survey('duplicate-question-names'), 'name', 'age'))->toBe(2)
        ->and([$count($survey('unbalanced-group'), 'type', 'begin_group'), $count($survey('unbalanced-group'), 'type', 'end_group')])->toBe([1, 0])
        ->and([$count($survey('unbalanced-repeat'), 'type', 'begin_repeat'), $count($survey('unbalanced-repeat'), 'type', 'end_repeat')])->toBe([0, 1])
        ->and($count($survey('missing-choice-list'), 'type', 'select_one colours'))->toBe(1)
        ->and($count($choices('missing-choice-list'), 'list_name', 'colours'))->toBe(0)
        ->and($count($choices('duplicate-choices'), 'name', '1'))->toBe(2)
        ->and($count($survey('or-other'), 'type', 'select_one yn or_other'))->toBe(1)
        ->and(array_column($survey('missing-module-key'), 'module'))->toBe(['people', '', '   '])
        ->and($count(fixtureSheets('workbooks/warnings/unused-choice-list.xlsx')['choices'], 'list_name', 'colours'))->toBe(2)
        ->and($count(fixtureSheets('workbooks/warnings/unused-choice-list.xlsx')['survey'], 'type', 'select_one colours'))->toBe(0);
});
