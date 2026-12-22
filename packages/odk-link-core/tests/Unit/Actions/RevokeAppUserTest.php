<?php

/*
 * C5 design, sections 2, 6.3 and 7: revoking an app user. ODK Central is told first, so the platform never
 * shows "revoked" while the token still works, and the call can be made again after a failure on either side.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Actions\EnsureAppUser;
use Stats4sd\OdkLink\Core\Actions\RevokeAppUser;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\AppUserProvisioner;
use Stats4sd\OdkLink\Core\Enums\AppUserScope;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

function revokeAppUser(AppUser $appUser): AppUser
{
    return app(RevokeAppUser::class)->handle(accessActor(), $appUser);
}

beforeEach(function () {
    config()->set('odk-link.odk.platform_project_id', null);
    $this->central = (new FakeOdkCentral)->fake();
    $this->team = Team::factory()->create();
    $this->project = projectOnCentral($this->team);
    $this->appUsers = "/projects/{$this->project->central_project_id}/app-users";
});

it('is guarded as a change to the app user', function () {
    $appUser = finishedAppUser($this->project);

    expectGuarded(
        fn (Actor $by) => app(RevokeAppUser::class)->handle($by, $appUser),
        Ability::AppUsersManage,
        $appUser,
        Access::Change,
    );

    expect($appUser->refresh()->revoked_at)->not->toBeNull()
        ->and($this->central->requests('DELETE', "{$this->appUsers}/*"))->toHaveCount(1);
});

it('deletes the app user on ODK Central, then stamps the row, clears its token and removes its forms', function () {
    $appUser = finishedAppUser($this->project);
    $form = accessForm($this->central, $this->project, 'synthetic_form');
    wantAccess($appUser, $form);
    $other = finishedAppUser($this->project, 'Another Enumerator');
    wantAccess($other, $form);
    $token = $appUser->token;
    $this->freezeSecond();

    $sent = centralRequestsDuring($this->central, function () use (&$revoked, $appUser) {
        $revoked = revokeAppUser($appUser);
    });

    expect($sent)->toBe(["DELETE {$this->appUsers}/{$appUser->central_id}"])
        ->and($revoked->is($appUser))->toBeTrue()
        ->and($revoked->revoked_at->equalTo(now()))->toBeTrue()
        ->and(DB::table('odk_app_users')->where('id', $appUser->id)->value('token'))->toBeNull()
        ->and($revoked->central_id)->toBe($appUser->central_id)
        ->and(formsWantedFor($appUser))->toBe([])
        ->and(array_column(appUsersOnCentral($this->project), 'id'))->toBe([$other->central_id])
        // ODK Central refuses the token at once: 403, recorded.
        ->and(centralApi()->get("/key/{$token}/projects/{$this->project->central_project_id}/forms/synthetic_form")->status())->toBe(403)
        ->and($other->refresh()->revoked_at)->toBeNull()
        ->and(formsWantedFor($other))->toBe([$form->id]);
});

it('tells ODK Central before it writes anything here', function () {
    $appUser = finishedAppUser($this->project);
    $duringTheRequest = null;
    $this->central->duringNext('DELETE', "{$this->appUsers}/*", function () use (&$duringTheRequest, $appUser) {
        $duringTheRequest = [$appUser->fresh()->revoked_at, DB::transactionLevel()];
    });
    $suiteLevel = DB::transactionLevel();

    revokeAppUser($appUser);

    expect($duringTheRequest)->toBe([null, $suiteLevel]);
});

it('leaves the row live when ODK Central does not answer, and the same call again finishes', function (Closure $arrange) {
    $appUser = finishedAppUser($this->project);
    $arrange($this->central, $this->appUsers);

    expect(fn () => revokeAppUser($appUser))->toThrow(CentralRequestFailed::class)
        ->and($appUser->refresh()->revoked_at)->toBeNull()
        ->and($appUser->token)->toBeString();

    $revoked = revokeAppUser($appUser);

    expect($revoked->revoked_at)->not->toBeNull()
        ->and(appUsersOnCentral($this->project))->toBe([]);
})->with([
    'the request never arrived' => [fn (FakeOdkCentral $central, string $appUsers) => $central->timeOutNext('DELETE', "{$appUsers}/*")],
    // ODK Central deleted it and the answer was lost: the second DELETE is answered 404, which is "done".
    'the answer was lost' => [fn (FakeOdkCentral $central, string $appUsers) => $central->loseAnswerOf('DELETE', "{$appUsers}/*")],
]);

it('finishes a revocation that stopped after ODK Central and before the row was written', function () {
    $appUser = finishedAppUser($this->project);
    centralApi()->delete("{$this->appUsers}/{$appUser->central_id}");

    $revoked = revokeAppUser($appUser);

    expect($revoked->revoked_at)->not->toBeNull()
        ->and(DB::table('odk_app_users')->where('id', $appUser->id)->value('token'))->toBeNull();
});

it('sends nothing and writes nothing for an app user that is already revoked', function () {
    $appUser = finishedAppUser($this->project);
    revokeAppUser($appUser);
    $this->travel(5)->minutes();
    $before = DB::table('odk_app_users')->where('id', $appUser->id)->first();

    $sent = centralRequestsDuring($this->central, function () use (&$again, $appUser) {
        $again = revokeAppUser($appUser);
    });

    expect($sent)->toBe([])
        ->and($again->is($appUser))->toBeTrue()
        ->and(DB::table('odk_app_users')->where('id', $appUser->id)->first())->toEqual($before);
});

it('revokes what ODK Central made for an unfinished app user, found by its name', function () {
    $unfinished = AppUser::factory()->create(['project_id' => $this->project->id, 'display_name' => 'Synthetic Enumerator']);
    $left = appUserLeftOnCentral($this->project, 'Synthetic Enumerator');
    $othersOwn = finishedAppUser($this->project, 'Another Enumerator');

    $sent = centralRequestsDuring($this->central, fn () => revokeAppUser($unfinished));

    expect($sent)->toBe(["GET {$this->appUsers}", "DELETE {$this->appUsers}/{$left['id']}"])
        ->and($unfinished->refresh()->revoked_at)->not->toBeNull()
        ->and(array_column(appUsersOnCentral($this->project), 'id'))->toBe([$othersOwn->central_id]);
});

it('revokes an unfinished app user that ODK Central never had, deleting nothing there', function () {
    $unfinished = AppUser::factory()->create(['project_id' => $this->project->id, 'display_name' => 'Synthetic Enumerator']);
    finishedAppUser($this->project, 'Another Enumerator');

    revokeAppUser($unfinished);

    expect($unfinished->refresh()->revoked_at)->not->toBeNull()
        ->and($this->central->requests('DELETE'))->toBe([]);
});

it('lets the shared app user be revoked, and the next ensure makes a new one', function () {
    $first = app(EnsureAppUser::class)->handle(accessActor(), $this->team);

    revokeAppUser($first);
    $second = app(EnsureAppUser::class)->handle(accessActor(), $this->team);

    expect($second->is($first))->toBeFalse()
        ->and($second->scope)->toBe(AppUserScope::Owner)
        ->and($second->central_id)->not->toBe($first->central_id)
        ->and(array_column(appUsersOnCentral($this->project), 'id'))->toBe([$second->central_id]);
});

it('revokes the app user of an owner that is no longer active, when the provisioner is asked directly', function () {
    $appUser = finishedAppUser($this->project);
    $this->team->update(['archived_at' => now()]);

    $revoked = app(AppUserProvisioner::class)->revoke($appUser);

    expect($revoked->revoked_at)->not->toBeNull()
        ->and(appUsersOnCentral($this->project))->toBe([]);
});

it('refuses an app user that no longer exists', function () {
    $appUser = finishedAppUser($this->project);
    $appUser->delete();

    $sent = centralRequestsDuring($this->central, fn () => expect(fn () => revokeAppUser($appUser))->toThrow(OwnerMismatch::class));

    expect($sent)->toBe([]);
});
