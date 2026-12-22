<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Stats4sd\OdkLink\Core\Models\OdkLink\OdkProject;
use Stats4sd\OdkLink\Core\Models\OdkLink\Xlsform;
use Stats4sd\OdkLink\Core\Services\OdkLinkService;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

// Build a minimal Xlsform graph via DB-level inserts to skip the complex booted() hooks
// (XlsformTemplate::created → OdkLinkService calls; Xlsform::created → setup() dispatch).

function arrangeFormService(object $test): void
{
    Cache::flush();
    Queue::fake();

    $teamId = DB::table('teams')->insertGetId([
        'name' => 'Form Test Team',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    OdkProject::create([
        'id' => 99,
        'name' => 'Test ODK Project',
        'owner_type' => Team::class,
        'owner_id' => $teamId,
    ]);

    $templateId = DB::table('xlsform_templates')->insertGetId([
        'title' => 'Test Template',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $xlsformId = DB::table('xlsforms')->insertGetId([
        'xlsform_template_id' => $templateId,
        'owner_id' => $teamId,
        'title' => 'Test Survey',
        'odk_id' => 'test-form-001',
        'has_latest_template' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $test->xlsform = Xlsform::find($xlsformId);
}

// ─── getXlsformDraftDetails ───────────────────────────────────────────────────

it('getXlsformDraftDetails GETs the draft from ODK Central and returns the decoded JSON', function () {
    arrangeFormService($this);
    Http::fake([
        'https://odk.test/v1/sessions' => Http::response(['token' => 'fake'], 200),
        'https://odk.test/v1/projects/99/forms/test-form-001/draft' => Http::response([
            'xmlFormId' => 'test-form-001',
            'draftToken' => 'tok123',
            'version' => '2024-01-01',
            'enketoId' => 'enketo-abc',
            'updatedAt' => '2024-01-01T00:00:00Z',
        ], 200),
    ]);

    $result = app(OdkLinkService::class)->getXlsformDraftDetails($this->xlsform);

    expect($result['xmlFormId'])->toBe('test-form-001')
        ->and($result['draftToken'])->toBe('tok123')
        ->and($result['enketoId'])->toBe('enketo-abc');

    Http::assertSent(
        fn ($req) => $req->url() === 'https://odk.test/v1/projects/99/forms/test-form-001/draft'
    );
})->skip(restoreIn('C5', 'L88', 'OdkFormService was removed; request shapes of the C5 transport'));

// ─── archiveForm ─────────────────────────────────────────────────────────────

it('archiveForm PATCHes state=closed to the form URL', function () {
    arrangeFormService($this);
    Http::fake([
        'https://odk.test/v1/sessions' => Http::response(['token' => 'fake'], 200),
        'https://odk.test/v1/projects/99/forms/test-form-001' => Http::response(['state' => 'closed'], 200),
    ]);

    app(OdkLinkService::class)->archiveForm($this->xlsform);

    Http::assertSent(
        fn ($req) => $req->url() === 'https://odk.test/v1/projects/99/forms/test-form-001'
        && $req['state'] === 'closed'
    );
})->skip(restoreIn('C9', 'L97', 'OdkFormService was removed; closing a form on archive'));

it('archiveForm sets xlsform.is_active to false in the database', function () {
    arrangeFormService($this);
    Http::fake([
        'https://odk.test/v1/sessions' => Http::response(['token' => 'fake'], 200),
        'https://odk.test/v1/projects/99/forms/test-form-001' => Http::response(['state' => 'closed'], 200),
    ]);

    app(OdkLinkService::class)->archiveForm($this->xlsform);

    $this->assertDatabaseHas('xlsforms', [
        'id' => $this->xlsform->id,
        'is_active' => 0,
    ]);
})->skip(restoreIn('C9', 'L97', 'OdkFormService was removed; closing a form on archive'));

// ─── unArchiveForm ────────────────────────────────────────────────────────────

it('unArchiveForm PATCHes state=open to the form URL', function () {
    arrangeFormService($this);
    Http::fake([
        'https://odk.test/v1/sessions' => Http::response(['token' => 'fake'], 200),
        'https://odk.test/v1/projects/99/forms/test-form-001' => Http::response(['state' => 'open'], 200),
    ]);

    app(OdkLinkService::class)->unArchiveForm($this->xlsform);

    Http::assertSent(
        fn ($req) => $req->url() === 'https://odk.test/v1/projects/99/forms/test-form-001'
        && $req['state'] === 'open'
    );
})->skip(restoreIn('C9', 'L97', 'OdkFormService was removed; reopening a form'));

// ─── deleteForm ───────────────────────────────────────────────────────────────

it('deleteForm DELETEs the form on ODK Central and returns true', function () {
    arrangeFormService($this);
    Http::fake([
        'https://odk.test/v1/sessions' => Http::response(['token' => 'fake'], 200),
        'https://odk.test/v1/projects/99/forms/test-form-001' => Http::response([], 200),
    ]);

    $result = app(OdkLinkService::class)->deleteForm($this->xlsform);

    expect($result)->toBeTrue();
    Http::assertSent(
        fn ($req) => $req->url() === 'https://odk.test/v1/projects/99/forms/test-form-001'
        && $req->method() === 'DELETE'
    );
})->skip(restoreIn('C5', 'L88, P17', 'OdkFormService was removed; review "delete on Central first" (P17) at restore'));

it('deleteForm returns true without re-throwing when ODK Central responds 404', function () {
    arrangeFormService($this);
    Http::fake([
        'https://odk.test/v1/sessions' => Http::response(['token' => 'fake'], 200),
        'https://odk.test/v1/projects/99/forms/test-form-001' => Http::response(['message' => 'not found'], 404),
    ]);

    $result = app(OdkLinkService::class)->deleteForm($this->xlsform);

    expect($result)->toBeTrue();
})->skip(restoreIn('C5', 'L88, P17', 'OdkFormService was removed; review "delete on Central first" (P17) at restore'));
