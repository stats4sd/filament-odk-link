<?php

/**
 * The parser cases live in Workbook/WorkbookParserChoicesTest.php. This case documents behaviour C3b restores.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Imports\XlsformTemplate\XlsformTemplateChoiceListImport;

function arrangeChoiceListImport(object $test): void
{
    $test->template = makeXlsformTemplate();
    $test->version = addModuleVersion($test->template, 'demographics');
}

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
