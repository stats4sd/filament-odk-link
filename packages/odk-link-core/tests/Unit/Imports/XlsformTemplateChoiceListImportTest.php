<?php

/**
 * The first two cases were restored in C3a against the workbook parser (the fuller cases are in
 * Workbook/WorkbookParserChoicesTest.php). The third documents behaviour C3b restores.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedChoiceList;
use Stats4sd\OdkLink\Core\Imports\XlsformTemplate\XlsformTemplateChoiceListImport;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

function arrangeChoiceListImport(object $test): void
{
    $test->template = makeXlsformTemplate();
    $test->version = addModuleVersion($test->template, 'demographics');
}

it('ignores non-select rows', function () {
    $workbook = parseWorkbook(WorkbookBuilder::small()->survey([['module' => 'demographics', 'type' => 'text', 'name' => 'q']])->path());

    expect($workbook->surveyRow('q')->listName)->toBeNull()
        ->and($workbook->choiceList('yn')->used)->toBeFalse();
});

// The list belongs to the template, not to a module version, and whether owners may change it is an admin
// setting (A2), so neither is read from the workbook any more.
it('builds a choice list for a select_one row, deriving the list name from the type', function () {
    $workbook = parseWorkbook(WorkbookBuilder::small()->survey([['module' => 'demographics', 'type' => 'select_one yn', 'name' => 'consent']])->path());
    $choiceList = $workbook->choiceList($workbook->surveyRow('consent')->listName);

    expect($choiceList)->toBeInstanceOf(ParsedChoiceList::class)
        ->and($choiceList->listName)->toBe('yn')
        ->and($choiceList->used)->toBeTrue();
});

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
