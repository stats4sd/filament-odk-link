<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Jobs\PrepareSurveyRowPaths;
use Stats4sd\OdkLink\Core\Models\OdkLink\SurveyRow;

// Builds the survey-row paths and repeat-group paths from the row ordering.
function arrangeSurveyRowPaths(object $test): void
{
    $test->version = addModuleVersion(makeXlsformTemplate(), 'mod');

    $rows = [
        ['row_number' => 1, 'name' => 'g1', 'type' => 'begin_group'],
        ['row_number' => 2, 'name' => 'q1', 'type' => 'text'],
        ['row_number' => 3, 'name' => 'eg', 'type' => 'end_group'],
        ['row_number' => 4, 'name' => 'r1', 'type' => 'begin_repeat'],
        ['row_number' => 5, 'name' => 'q2', 'type' => 'text'],
        ['row_number' => 6, 'name' => 'er', 'type' => 'end_repeat'],
    ];

    foreach ($rows as $row) {
        DB::table('survey_rows')->insert([
            ...$row,
            'xlsform_module_version_id' => $test->version->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    (new PrepareSurveyRowPaths($test->version))->handle();

    $test->rows = SurveyRow::where('xlsform_module_version_id', $test->version->id)
        ->get()
        ->keyBy('name');
}

it('nests group children under the group path and unwinds at end_group', function () {
    arrangeSurveyRowPaths($this);
    expect($this->rows['g1']->path)->toBe('/g1/')
        ->and($this->rows['q1']->path)->toBe('/g1/q1')
        ->and($this->rows['eg']->path)->toBe('/');
})->skip(restoreIn('C3', 'L85, L95', 'PrepareSurveyRowPaths was removed; odk_survey_rows.path and repeat paths'));

it('resets the path inside a repeat and records the repeat_group_path', function () {
    arrangeSurveyRowPaths($this);
    expect($this->rows['r1']->path)->toBe('/')
        ->and($this->rows['r1']->repeat_group_path)->toBe('/r1/')
        ->and($this->rows['q2']->path)->toBe('/q2')
        ->and($this->rows['q2']->repeat_group_path)->toBe('/r1/');
})->skip(restoreIn('C3', 'L85, L95', 'PrepareSurveyRowPaths was removed; odk_survey_rows.path and repeat paths'));

it('clears the repeat_group_path after the repeat closes', function () {
    arrangeSurveyRowPaths($this);
    expect($this->rows['er']->path)->toBe('/')
        ->and($this->rows['er']->repeat_group_path)->toBeNull();
})->skip(restoreIn('C3', 'L85, L95', 'PrepareSurveyRowPaths was removed; odk_survey_rows.path and repeat paths'));
