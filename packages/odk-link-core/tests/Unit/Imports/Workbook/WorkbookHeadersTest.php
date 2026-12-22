<?php

/*
 * F11, U29: a header keeps the text its author typed. Nothing is slugged, so `bind::odk:length` reaches
 * `extra` under that exact name, and a column is recognised whatever its capitalisation.
 */

use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueSeverity;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedText;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

/** The survey sheet of a one-question workbook with these extra cells on the question. */
function workbookWithSurveyCells(array $cells): string
{
    return WorkbookBuilder::small()
        ->survey([['module' => 'people', 'type' => 'text', 'name' => 'q1', 'label::English (en)' => 'Question', ...$cells]])
        ->path();
}

it('keeps a column the platform does not know under its exact header, in workbook order', function () {
    $path = workbookWithSurveyCells([
        'bind::odk:length' => 80,
        'body::accuracyThreshold' => 5,
        'empty_extra' => null,
        'instance::odk:Custom Thing' => 'kept as typed',
    ]);

    expect(parseWorkbook($path)->surveyRow('q1')->extra)->toBe([
        ['header' => 'bind::odk:length', 'value' => '80'],
        ['header' => 'body::accuracyThreshold', 'value' => '5'],
        ['header' => 'instance::odk:Custom Thing', 'value' => 'kept as typed'],
    ]);
});

it('keeps bind::odk:length of the template fixture out of the known columns', function () {
    $row = parseWorkbook(workbookPath('template-v1.xlsx'))->surveyRow('respondent_name');

    expect($row->extra)->toBe([['header' => 'bind::odk:length', 'value' => '80']])
        ->and($row->columns['required'])->toBe('yes');
});

it('matches a known column whatever its capitalisation or outer spaces', function () {
    $path = WorkbookBuilder::small()
        ->sheet('survey', [
            ['Module', ' TYPE ', 'Name', 'Label::Espanol (es)', 'Relevant', 'ReadOnly', 'Media::Image::Espanol (es)'],
            ['people', 'text', 'q1', 'Pregunta', '${q0} = 1', 'yes', 'foto.png'],
        ])
        ->settings(['default_language' => 'Espanol (es)'])
        ->path();

    $workbook = parseWorkbook($path);
    $row = $workbook->surveyRow('q1');

    expect(workbookErrorCodes($path))->toBe([])
        ->and($row->type)->toBe('text')
        ->and($row->columns['relevant'])->toBe('${q0} = 1')
        ->and($row->columns['read_only'])->toBe('yes')
        ->and($row->extra)->toBe([])
        ->and(array_map(fn (ParsedText $text) => [$text->field, $text->languageTag, $text->text], $row->texts))
        ->toBe([[TextField::Label, 'es', 'Pregunta'], [TextField::Image, 'es', 'foto.png']]);
});

it('reads Label::Espanol (es) of the real fieldwork workbook as a Spanish label', function () {
    $workbook = parseWorkbook(workbookPath('assets:Test Mini HOLPA Fieldwork Survey.xlsx'));

    expect(array_map(fn ($language) => $language->tag, $workbook->languages))->toBe(['en', 'es'])
        ->and($workbook->surveyRow('endtime')->text(TextField::Label, 'es'))->toBe('Estos campos…')
        ->and($workbook->issues->codes(IssueSeverity::Error))->toBe([]);
});

it('gives the text fields their column names, media with or without its prefix', function (string $header, TextField $field) {
    $texts = parseWorkbook(workbookWithSurveyCells([$header => 'value']))->surveyRow('q1')->texts;

    expect(array_map(fn (ParsedText $text) => [$text->field, $text->languageTag, $text->text], $texts))
        ->toContain([$field, 'en', 'value']);
})->with([
    ['hint::English (en)', TextField::Hint],
    ['guidance_hint::English (en)', TextField::GuidanceHint],
    ['constraint_message::English (en)', TextField::ConstraintMessage],
    ['required_message::English (en)', TextField::RequiredMessage],
    ['image::English (en)', TextField::Image],
    ['media::audio::English (en)', TextField::Audio],
    ['media::video::English (en)', TextField::Video],
    ['media::big-image::English (en)', TextField::BigImage],
    ['big-image', TextField::BigImage],
    ['media::image', TextField::Image],
]);

it('stores every expression column as typed, including trigger and a required expression', function () {
    $cells = [
        'relevant' => '${age} > 18',
        'constraint' => '. >= 0',
        'calculation' => 'concat(${a}, " ", ${b})',
        'required' => '${consent} = \'1\'',
        'read_only' => 'yes',
        'default' => 0,
        'repeat_count' => 0,
        'appearance' => 'minimal',
        'parameters' => 'max-pixels=1024',
        'choice_filter' => 'region=${region}',
        'trigger' => '${age}',
    ];

    expect(parseWorkbook(workbookWithSurveyCells($cells))->surveyRow('q1')->columns)->toBe([...$cells, 'default' => '0', 'repeat_count' => '0']);
});

it('reports a header that occurs twice, by its column letters', function (array $headers, string $sheet, string $column, array $letters) {
    $builder = WorkbookBuilder::small();
    $path = $sheet === 'survey'
        ? $builder->sheet('survey', [$headers, ['people', 'text', 'q1', 'a', 'b']])->path()
        : $builder->sheet('choices', [$headers, ['yn', '1', 'a', 'b']])->path();

    $issue = workbookIssue(workbookIssues($path), 'column_duplicate');

    expect($issue->severity)->toBe(IssueSeverity::Error)
        ->and($issue->sheet)->toBe($sheet)
        ->and($issue->params)->toBe(['sheet' => $sheet, 'column' => $column, 'columns' => $letters]);
})->with([
    'a known column' => [['module', 'type', 'name', 'relevant', 'Relevant'], 'survey', 'relevant', ['D', 'E']],
    'both spellings of read_only' => [['module', 'type', 'name', 'read_only', 'readonly'], 'survey', 'read_only', ['D', 'E']],
    'an unknown column' => [['module', 'type', 'name', 'bind::odk:length', 'BIND::odk:length'], 'survey', 'bind::odk:length', ['D', 'E']],
    'a choices column' => [['list_name', 'name', 'region', 'region'], 'choices', 'region', ['C', 'D']],
]);

it('ignores a column with no header and warns when it holds data', function () {
    $path = WorkbookBuilder::small()
        ->sheet('survey', [
            ['module', 'type', 'name', null, 'label::English (en)', null],
            ['people', 'text', 'q1', 'stray', 'Question', null],
            ['people', 'text', 'q2', null, 'Another', 'also stray'],
        ])
        ->path();

    $issues = workbookIssues($path);
    $issue = workbookIssue($issues, 'column_without_header');

    expect($issues->codes(IssueSeverity::Error))->toBe([])
        ->and($issue->severity)->toBe(IssueSeverity::Warning)
        ->and($issue->params)->toBe(['sheet' => 'survey', 'columns' => ['D', 'F']])
        ->and(parseWorkbook($path)->surveyRow('q1')->extra)->toBe([]);
});

it('reports a required column that is missing', function (string $sheet, array $cells, string $column) {
    $path = WorkbookBuilder::small()->sheet($sheet, $cells)->path();
    $issue = workbookIssue(workbookIssues($path), 'column_missing');

    expect($issue->params)->toBe(['sheet' => $sheet, 'column' => $column])
        ->and(workbookErrorCodes($path))->toBe(['column_missing']);
})->with([
    'survey type' => ['survey', [['module', 'name'], ['people', 'q1']], 'type'],
    'survey name' => ['survey', [['module', 'type'], ['people', 'text']], 'name'],
    'survey module' => ['survey', [['type', 'name'], ['text', 'q1']], 'module'],
    'choices list_name' => ['choices', [['name', 'label::English (en)'], ['1', 'Yes']], 'list_name'],
    'choices name' => ['choices', [['list_name', 'label::English (en)'], ['yn', 'Yes']], 'name'],
]);

it('drops localisable_module and localisable with a warning each', function () {
    $path = WorkbookBuilder::small()
        ->survey([['module' => 'people', 'type' => 'select_one yn', 'name' => 'q1', 'label::English (en)' => 'Question', 'localisable_module' => 'yes']])
        ->choices([['localisable' => 'yes', 'list_name' => 'yn', 'name' => '1', 'label::English (en)' => 'Yes']])
        ->path();

    $issues = workbookIssues($path);
    $workbook = parseWorkbook($path);
    $ignored = array_values(array_filter($issues->all(), fn ($issue) => $issue->code === 'column_ignored'));

    expect(array_map(fn ($issue) => [$issue->severity, $issue->params], $ignored))->toBe([
        [IssueSeverity::Warning, ['sheet' => 'survey', 'column' => 'localisable_module']],
        [IssueSeverity::Warning, ['sheet' => 'choices', 'column' => 'localisable']],
    ])
        ->and($issues->codes(IssueSeverity::Error))->toBe([])
        ->and($workbook->surveyRow('q1')->extra)->toBe([])
        ->and($workbook->choiceList('yn')->extraFields)->toBe([])
        ->and($workbook->choiceList('yn')->choices[0]->extra)->toBe([]);
});

it('warns about a formula cell, except the version the platform replaces', function () {
    $path = WorkbookBuilder::small()
        ->survey([['module' => 'people', 'type' => 'calculate', 'name' => 'total', 'calculation' => '=1+1']])
        ->settings(['form_id' => 'formulas', 'version' => '=NOW()', 'default_language' => 'English (en)'])
        ->path();

    $issues = workbookIssues($path);
    $issue = workbookIssue($issues, 'formula_cell');

    expect($issue->severity)->toBe(IssueSeverity::Warning)
        ->and($issue->params)->toBe(['sheet' => 'survey', 'cells' => ['D2']])
        ->and(parseWorkbook($path)->surveyRow('total')->columns['calculation'])->toBe('=1+1')
        ->and(parseWorkbook($path)->settings->values['version'])->toBe('=NOW()');
});

it('reads the settings row by header in any column order, known keys in lower case', function () {
    $path = WorkbookBuilder::small()
        ->sheet('settings', [
            ['Version', 'instance_name', 'custom Key', 'FORM_ID', 'style', 'form_title', 'default_language', 'blank'],
            [2026010101, 'concat(${a}, "-", ${b})', 'kept', 'my_form', 'pages', 'My form', 'English (en)', '  '],
            ['ignored', 'second', 'row', 'is', 'not', 'read', 'at', 'all'],
        ])
        ->path();

    $settings = parseWorkbook($path)->settings;

    expect($settings->sheetPresent)->toBeTrue()
        ->and($settings->values)->toBe([
            'version' => '2026010101',
            'instance_name' => 'concat(${a}, "-", ${b})',
            'custom Key' => 'kept',
            'form_id' => 'my_form',
            'style' => 'pages',
            'form_title' => 'My form',
            'default_language' => 'English (en)',
        ])
        ->and($settings->instanceName)->toBe('concat(${a}, "-", ${b})')
        ->and($settings->defaultLanguageTag)->toBe('en');
});

it('imports a workbook with no settings sheet, with a warning and no default language', function () {
    $path = WorkbookBuilder::small()->withoutSheet('settings')->path();
    $issues = workbookIssues($path);
    $settings = parseWorkbook($path)->settings;

    expect($issues->codes())->toBe(['settings_sheet_missing'])
        ->and($issues->hasErrors())->toBeFalse()
        ->and($settings->sheetPresent)->toBeFalse()
        ->and($settings->values)->toBe([])
        ->and($settings->defaultLanguageTag)->toBeNull();
});
