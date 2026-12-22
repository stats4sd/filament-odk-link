<?php

/*
 * The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at
 * the milestone its skip names. The draft details and the two delete cases were restored in C5a as
 * `Unit/Central/EndpointsTest` (`FormsEndpoint::draft()` and `delete()`).
 */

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
