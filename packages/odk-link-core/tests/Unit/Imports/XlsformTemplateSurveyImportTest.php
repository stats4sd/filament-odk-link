<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use Stats4sd\OdkLink\Core\Imports\XlsformTemplate\XlsformTemplateSurveyImport;
use Stats4sd\OdkLink\Core\Models\OdkLink\SurveyRow;

// Construct the importer against a real (DB-inserted) module version so the
// internal getModuleVersionAndNameFromRow() short-circuit returns it directly.
function arrangeSurveyImport(object $test): void
{
    $template = makeXlsformTemplate();
    $test->version = addModuleVersion($template, 'demographics');
    $test->choiceList = addChoiceList($test->version, 'yn');

    $test->translatableHeadings = collect(['label::English (en)', 'hint::English (en)']);

    $test->makeImport = fn () => new XlsformTemplateSurveyImport($test->version, $test->translatableHeadings);
}

it('maps the core XLSForm spec columns onto a SurveyRow', function () {
    arrangeSurveyImport($this);
    $import = ($this->makeImport)();
    $import->rememberRowNumber(2);

    $row = $import->model([
        'type' => 'text',
        'name' => 'full_name',
        'relevant' => '${age} > 18',
        'appearance' => 'multiline',
        'label::English (en)' => 'Your name',
    ]);

    expect($row)->toBeInstanceOf(SurveyRow::class)
        ->and($row->name)->toBe('full_name')
        ->and($row->type)->toBe('text')
        ->and($row->relevant)->toBe('${age} > 18')
        ->and($row->appearance)->toBe('multiline')
        ->and($row->row_number)->toBe(2)
        ->and($row->xlsform_module_version_id)->toBe($this->version->id)
        ->and($row->updated_during_import)->toBeTrue();
})->skip(restoreIn('C3', 'F11', 'XlsformTemplateSurveyImport was removed; re-point at the C3 import'));

it('coerces the required column to a boolean', function (string $input, bool $expected) {
    arrangeSurveyImport($this);
    $import = ($this->makeImport)();
    $import->rememberRowNumber(1);

    $row = $import->model(['type' => 'text', 'name' => 'q', 'required' => $input]);

    expect($row->required)->toBe($expected);
})->with([
    ['yes', true],
    ['true', true],
    ['1', true],
    ['no', false],
    ['false', false],
    ['anything-else', false],
])->skip(retireWithApproval('F11', 'asserts the defect: required expressions are lost when coerced to a boolean'));

it('bundles non-spec, non-translatable columns into the properties json', function () {
    arrangeSurveyImport($this);
    $import = ($this->makeImport)();
    $import->rememberRowNumber(1);

    $row = $import->model([
        'type' => 'text',
        'name' => 'q',
        'label::English (en)' => 'Q',   // translatable → excluded
        'read_only' => 'yes',           // custom property → bundled
    ]);

    expect($row->properties->toArray())->toBe(['read_only' => 'yes']);
})->skip(restoreIn('C3', 'F11', 'XlsformTemplateSurveyImport was removed; re-point at the C3 import'));

it('links the choice list for select_one questions', function () {
    arrangeSurveyImport($this);
    $import = ($this->makeImport)();
    $import->rememberRowNumber(1);

    $row = $import->model(['type' => 'select_one yn', 'name' => 'consent']);

    expect($row->choice_list_id)->toBe($this->choiceList->id);
})->skip(restoreIn('C3', 'F11', 'XlsformTemplateSurveyImport was removed; re-point at the C3 import'));

it('generates a name from the type and row number when the name is blank', function () {
    arrangeSurveyImport($this);
    $import = ($this->makeImport)();
    $import->rememberRowNumber(9);

    $row = $import->model(['type' => 'end_group', 'name' => '']);

    expect($row->name)->toBe('end_group_9');
})->skip(restoreIn('C3', 'F11', 'XlsformTemplateSurveyImport was removed; re-point at the C3 import'));

it('treats a row with no name and no type as empty', function () {
    arrangeSurveyImport($this);
    $import = ($this->makeImport)();

    expect($import->isEmptyWhen(['name' => '', 'type' => '']))->toBeTrue()
        ->and($import->isEmptyWhen(['name' => 'q', 'type' => 'text']))->toBeFalse();
})->skip(restoreIn('C3', 'F11', 'XlsformTemplateSurveyImport was removed; re-point at the C3 import'));

it('declares the composite upsert key', function () {
    arrangeSurveyImport($this);
    expect(($this->makeImport)()->uniqueBy())->toBe(['xlsform_module_version_id', 'name', 'type']);
})->skip(retireWithApproval('F11', 'asserts an implementation detail of a removed importer, not behaviour'));
