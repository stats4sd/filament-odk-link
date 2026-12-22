<?php

/*
 * What is left of the old project service's tests. The four cases of the project name moved to
 * `Unit/Central/ProjectProvisionerTest` (the rules of `ProjectIdentity`) in C5a, when the service was removed.
 * The P1 case, "createProjectAppUser creates the app user without giving it a role on the project", was
 * restored in C5b as `Unit/Central/AppUserProvisionerTest` "creates the app user without giving it a role on
 * the project".
 * Each case below is the expected behaviour of something a later step builds, kept skipped until then.
 */

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Stats4sd\OdkLink\Core\Services\OdkLinkService;

// Each test owns its own Http::fake() to prevent stub-merging issues.
// Only the cache is cleared globally so no test leaks a token.
beforeEach(function () {
    Cache::flush();
});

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
