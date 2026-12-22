<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Stats4sd\OdkLink\Core\Services\OdkLinkService;

beforeEach(function () {
    $teamId = DB::table('teams')->insertGetId([
        'name' => 'Controller Test Team',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $templateId = DB::table('xlsform_templates')->insertGetId([
        'title' => 'Template',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $xlsformId = DB::table('xlsforms')->insertGetId([
        'xlsform_template_id' => $templateId,
        'owner_id' => $teamId,
        'title' => 'Survey',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $versionId = DB::table('xlsform_versions')->insertGetId([
        'xlsform_id' => $xlsformId,
        'version' => '1',
        'odk_version' => '1',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->submissionId = DB::table('submissions')->insertGetId([
        'odk_id' => 'uuid-submission-1',
        'xlsform_version_id' => $versionId,
        'submitted_at' => now(),
        'content' => '{}',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

// Target design: the edit-return route is removed (C2, ledger L84). Until then it is reachable by
// a guest and calls Central with the platform's credentials (review P2).

it('does not register the submission update route', function () {
    expect(Route::has('submission.update'))->toBeFalse();
})->skip(fn () => knownDefect('P2'), 'P2 / L84 – restore in C2: the guest-reachable submission update route is still registered.');

it('answers 404 at the old submission update URL without calling Central', function () {
    $service = Mockery::mock(OdkLinkService::class);
    $service->shouldNotReceive('updateSubmission');
    app()->instance(OdkLinkService::class, $service);

    $this->get("/odk/submissions/{$this->submissionId}/update")
        ->assertNotFound();
})->skip(fn () => knownDefect('P2'), 'P2 / L84 – restore in C2: a guest request re-projects the submission with platform credentials and is redirected.');
