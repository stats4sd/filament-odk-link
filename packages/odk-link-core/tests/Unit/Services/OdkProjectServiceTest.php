<?php

/*
 * What is left of the old project service's tests. The four cases of the project name moved to
 * `Unit/Central/ProjectProvisionerTest` (the rules of `ProjectIdentity`) in C5a, when the service was removed.
 * Each case below is the expected behaviour of something a later step builds, kept skipped until then.
 */

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Stats4sd\OdkLink\Core\Models\OdkLink\OdkProject;
use Stats4sd\OdkLink\Core\Services\OdkLinkService;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

// Each test owns its own Http::fake() to prevent stub-merging issues.
// Only the cache is cleared globally so no test leaks a token.
beforeEach(function () {
    Cache::flush();
});

// ─── createProjectAppUser ─────────────────────────────────────────────────────

// Target design, section 6: an app user gets the `app-user` role on named published forms only,
// never a role on the project. Review P1: today it is made a project manager, and its token is in
// the QR code.
it('createProjectAppUser creates the app user without giving it a role on the project', function () {
    $team = Team::factory()->create();
    $odkProject = OdkProject::create([
        'id' => 99,
        'name' => 'Test Project',
        'owner_type' => get_class($team),
        'owner_id' => $team->id,
    ]);
    $central = (new FakeOdkCentral(projectId: 99))->fake();

    $appUser = app(OdkLinkService::class)->createProjectAppUser($odkProject);

    expect($central->requests('POST', '/projects/99/app-users'))->toHaveCount(1)
        ->and($central->projectRolesOf(99, $appUser['id']))->toBe([]);
})->skip(restoreIn('C5', 'P1 / L91', 'the app user is assigned the project manager role (form-level access is proved in C6).'));

// ─── updateProject ────────────────────────────────────────────────────────────

it('updateProject POSTs to the correct URL with the new name', function () {
    Http::fake([
        'https://odk.test/v1/sessions' => Http::response(['token' => 'fake'], 200),
        'https://odk.test/v1/projects/7' => Http::response(['id' => 7, 'name' => 'New Name'], 200),
    ]);

    app(OdkLinkService::class)->updateProject(7, 'New Name');

    Http::assertSent(
        fn ($req) => $req->url() === 'https://odk.test/v1/projects/7'
        && $req['name'] === 'New Name'
    );
})->skip(restoreIn('C9', 'L97', 'OdkLinkService was removed in C5a. C5 sets a project\'s name once and does not rename it (C5 design, question 6): decide with ArchiveOwner whether anything renames a project.'));

// ─── archiveProject ───────────────────────────────────────────────────────────

it('archiveProject POSTs archived=true to the project URL', function () {
    Http::fake([
        'https://odk.test/v1/sessions' => Http::response(['token' => 'fake'], 200),
        'https://odk.test/v1/projects/5' => Http::response(['id' => 5, 'name' => 'To Archive', 'archived' => true], 200),
    ]);

    app(OdkLinkService::class)->archiveProject(5, 'To Archive');

    Http::assertSent(
        fn ($req) => $req->url() === 'https://odk.test/v1/projects/5'
        && $req['archived'] === true
        && $req['name'] === 'To Archive'
    );
})->skip(restoreIn('C9', 'L97', 'OdkLinkService was removed in C5a; archiving a project on ODK Central is ArchiveOwner.'));
