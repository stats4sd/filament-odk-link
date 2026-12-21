<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Imports\XlsformTemplate\XlsformTemplateChoiceListImport;
use Stats4sd\OdkLink\Core\Models\OdkLink\ChoiceList;

function arrangeChoiceListImport(object $test): void
{
    $test->template = makeXlsformTemplate();
    $test->version = addModuleVersion($test->template, 'demographics');
}

it('ignores non-select rows', function () {
    arrangeChoiceListImport($this);
    $import = new XlsformTemplateChoiceListImport($this->version);

    expect($import->model(['type' => 'text', 'name' => 'q']))->toBeNull();
})->skip(restoreIn('C3', 'L18, F37', 'XlsformTemplateChoiceListImport was removed; re-point at the C3 import'));

it('builds a ChoiceList for a select_one row, deriving the list name from the type', function () {
    arrangeChoiceListImport($this);
    $import = new XlsformTemplateChoiceListImport($this->version);

    $choiceList = $import->model(['type' => 'select_one yn', 'name' => 'consent']);

    expect($choiceList)->toBeInstanceOf(ChoiceList::class)
        ->and($choiceList->list_name)->toBe('yn')
        ->and($choiceList->xlsform_module_version_id)->toBe($this->version->id)
        ->and($choiceList->is_localisable)->toBeFalse();
})->skip(restoreIn('C3', 'L18, F37', 'XlsformTemplateChoiceListImport was removed; re-point at the C3 import'));

it('marks the choice list localisable when the localisable column is truthy', function (mixed $input, bool $expected) {
    arrangeChoiceListImport($this);
    $import = new XlsformTemplateChoiceListImport($this->version);

    $choiceList = $import->model([
        'type' => 'select_multiple drinks',
        'name' => 'q',
        'localisable' => $input,
    ]);

    expect($choiceList->is_localisable)->toBe($expected);
})->with([
    ['yes', true],
    ['true', true],
    ['1', true],
    ['no', false],
    ['', false],
])->skip(retireWithApproval('D19', 'the locale layer is removed'));

// Target design, section 4: a select_one_from_file row gives the template an attachment definition
// under the file's name. Review F16: today the insert omits the NOT NULL `type` column and throws.
// The from_file branch resolves the template from the model directly, so the template is the
// import target here.
it('records the file a select_one_from_file row needs as an attachment of the template', function () {
    arrangeChoiceListImport($this);
    $import = new XlsformTemplateChoiceListImport($this->template);

    $import->model(['type' => 'select_one_from_file households.csv', 'name' => 'household']);

    expect(DB::table('required_media')->where('xlsform_template_id', $this->template->id)->pluck('name')->all())
        ->toBe(['households.csv']);
})->skip(restoreIn('C3', 'F16 / L56', 'recording the attachment fails on the NOT NULL required_media.type column.'));

it('declares the composite upsert key and empty-row rule', function () {
    arrangeChoiceListImport($this);
    $import = new XlsformTemplateChoiceListImport($this->version);

    expect($import->uniqueBy())->toBe(['xlsform_module_version_id', 'list_name'])
        ->and($import->isEmptyWhen(['type' => '']))->toBeTrue()
        ->and($import->isEmptyWhen(['type' => 'select_one yn']))->toBeFalse();
})->skip(retireWithApproval('F16', 'asserts an implementation detail of a removed importer, not behaviour'));
