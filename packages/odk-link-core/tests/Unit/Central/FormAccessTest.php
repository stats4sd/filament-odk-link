<?php

/*
 * C5 design, section 6.2 (P1, L91 in part): the one place an app user is assigned to a form on ODK Central.
 * The rows of `odk_app_user_forms` are what the platform wants; a sync makes ODK Central agree for one
 * published form, by reading first and writing only the difference. The role is `app-user` on the form and
 * never a role on the project.
 *
 * No form reaches ODK Central before C6, so a "published form" here is a form with a published build and a
 * published form on the fake.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stats4sd\OdkLink\Core\Central\FormAccess;
use Stats4sd\OdkLink\Core\Central\FormAccessResult;
use Stats4sd\OdkLink\Core\Enums\AppUserScope;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\AppUserForm;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

function syncAccess(Form $form): FormAccessResult
{
    return app(FormAccess::class)->sync($form);
}

function assignedAt(AppUser $appUser, Form $form): mixed
{
    return AppUserForm::query()->where('app_user_id', $appUser->id)->where('form_id', $form->id)->value('central_assigned_at');
}

beforeEach(function () {
    config()->set('odk-link.odk.platform_project_id', null);
    $this->central = (new FakeOdkCentral)->fake();
    $this->team = Team::factory()->create(['name' => 'Synthetic Team']);
    $this->project = projectOnCentral($this->team);
    $this->assignments = "/projects/{$this->project->central_project_id}/forms/synthetic_form/assignments/app-user";
});

it('asks nothing of ODK Central for a form that is not published, and records nothing', function () {
    $form = accessForm($this->central, $this->project, 'synthetic_form', published: false);
    finishedAppUser($this->project, 'Shared access', AppUserScope::Owner);

    $sent = centralRequestsDuring($this->central, function () use (&$result, $form) {
        $result = syncAccess($form);
    });

    expect($result->published)->toBeFalse()
        ->and($result->changed())->toBeFalse()
        ->and($sent)->toBe([])
        ->and(AppUserForm::query()->count())->toBe(0);
});

it('assigns the shared app user and the enumerators named for the form, and records when', function () {
    $form = accessForm($this->central, $this->project, 'synthetic_form');
    $shared = finishedAppUser($this->project, 'Shared access', AppUserScope::Owner);
    $named = finishedAppUser($this->project, 'Named Enumerator');
    $notNamed = finishedAppUser($this->project, 'Another Enumerator');
    wantAccess($named, $form);

    $result = syncAccess($form);

    expect($result->published)->toBeTrue()
        ->and($result->assigned)->toBe([$shared->central_id, $named->central_id])
        ->and($result->unassigned)->toBe([])
        ->and($result->unknown)->toBe([])
        ->and(assignedOnCentral($this->project, $form))->toBe([$shared->central_id, $named->central_id])
        ->and(assignedAt($shared, $form))->not->toBeNull()
        ->and(assignedAt($named, $form))->not->toBeNull()
        ->and(formsWantedFor($notNamed))->toBe([]);
});

it('gives the shared app user a form that was made after it', function () {
    $shared = finishedAppUser($this->project, 'Shared access', AppUserScope::Owner);
    $form = accessForm($this->central, $this->project, 'synthetic_form');

    syncAccess($form);

    expect(formsWantedFor($shared))->toBe([$form->id])
        ->and(assignedOnCentral($this->project, $form))->toBe([$shared->central_id]);
});

it('sends one GET and no write when ODK Central already agrees', function () {
    $form = accessForm($this->central, $this->project, 'synthetic_form');
    $shared = finishedAppUser($this->project, 'Shared access', AppUserScope::Owner);
    syncAccess($form);
    $stamp = assignedAt($shared, $form);
    $this->travel(5)->minutes();

    $sent = centralRequestsDuring($this->central, function () use (&$result, $form) {
        $result = syncAccess($form);
    });

    expect($sent)->toBe(["GET {$this->assignments}"])
        ->and($result->changed())->toBeFalse()
        ->and($result->published)->toBeTrue()
        ->and((string) assignedAt($shared, $form))->toBe((string) $stamp);
});

it('records an assignment ODK Central already has, without a POST', function (Closure $arrange) {
    $form = accessForm($this->central, $this->project, 'synthetic_form');
    $named = finishedAppUser($this->project, 'Named Enumerator');
    wantAccess($named, $form);
    $arrange($this->central, $this, $form, $named);

    $sent = centralRequestsDuring($this->central, function () use (&$result, $form) {
        $result = syncAccess($form);
    });

    expect($sent)->toBe(["GET {$this->assignments}"])
        ->and($result->assigned)->toBe([])
        ->and(assignedAt($named, $form))->not->toBeNull()
        ->and(assignedOnCentral($this->project, $form))->toBe([$named->central_id]);
})->with([
    'the call that assigned it stopped before it recorded it' => [function (FakeOdkCentral $central, $test, Form $form) {
        $central->loseAnswerOf('POST', "{$test->assignments}/*");

        expect(fn () => syncAccess($form))->toThrow(fn (CentralRequestFailed $failed) => expect($failed->outcomeUnknown)->toBeTrue());
    }],
    'it was assigned on ODK Central by hand' => [fn (FakeOdkCentral $central, $test, Form $form, AppUser $named) => assignOnCentral($test->project, $form, $named->central_id)],
]);

it('assigns again what was removed on ODK Central by hand', function () {
    $form = accessForm($this->central, $this->project, 'synthetic_form');
    $named = finishedAppUser($this->project, 'Named Enumerator');
    wantAccess($named, $form);
    syncAccess($form);
    centralApi()->delete("{$this->assignments}/{$named->central_id}");

    $result = syncAccess($form);

    expect($result->assigned)->toBe([$named->central_id])
        ->and(assignedOnCentral($this->project, $form))->toBe([$named->central_id]);
});

it('removes an assignment the platform no longer wants', function (Closure $noLongerWanted) {
    $form = accessForm($this->central, $this->project, 'synthetic_form');
    $kept = finishedAppUser($this->project, 'Kept Enumerator');
    $dropped = finishedAppUser($this->project, 'Dropped Enumerator');
    wantAccess($kept, $form);
    wantAccess($dropped, $form);
    syncAccess($form);
    $noLongerWanted($dropped, $form);

    $result = syncAccess($form);

    expect($result->unassigned)->toBe([$dropped->central_id])
        ->and($result->assigned)->toBe([])
        ->and(assignedOnCentral($this->project, $form))->toBe([$kept->central_id]);
})->with([
    'its row for the form is gone' => [fn (AppUser $dropped, Form $form) => AppUserForm::query()->where('app_user_id', $dropped->id)->delete()],
    'it is revoked here, with its row left behind' => [fn (AppUser $dropped) => $dropped->forceFill(['revoked_at' => now(), 'token' => null])->save()],
]);

it('leaves the assignment of an actor the platform does not know, and logs it', function () {
    $form = accessForm($this->central, $this->project, 'synthetic_form');
    $stranger = appUserLeftOnCentral($this->project, 'Made By Hand');
    assignOnCentral($this->project, $form, $stranger['id']);
    Log::spy();

    $result = syncAccess($form);

    expect($result->unknown)->toBe([$stranger['id']])
        ->and($result->unassigned)->toBe([])
        ->and(assignedOnCentral($this->project, $form))->toBe([$stranger['id']])
        ->and($this->central->requests('DELETE'))->toBe([]);

    Log::shouldHaveReceived('warning')->once()->with(
        'A form on ODK Central is assigned to an app user the platform does not know. It is left as it is.',
        ['form_id' => $form->id, 'central_project_id' => $this->project->central_project_id, 'actors' => [$stranger['id']]],
    );
});

it('does not assign an app user that is unfinished, revoked or of another project', function () {
    $form = accessForm($this->central, $this->project, 'synthetic_form');
    $unfinished = AppUser::factory()->create(['project_id' => $this->project->id]);
    $revoked = finishedAppUser($this->project, 'Revoked Enumerator');
    $revoked->forceFill(['revoked_at' => now(), 'token' => null])->save();
    $otherProjects = finishedAppUser(projectOnCentral(Team::factory()->create()), 'Other Team Enumerator');
    wantAccess($unfinished, $form);
    wantAccess($revoked, $form);
    wantAccess($otherProjects, $form);

    $result = syncAccess($form);

    expect($result->assigned)->toBe([])
        ->and(assignedOnCentral($this->project, $form))->toBe([])
        ->and(AppUserForm::query()->whereNotNull('central_assigned_at')->count())->toBe(0);
});

it('never makes an assignment on the project, and always uses the app-user role', function () {
    $form = accessForm($this->central, $this->project, 'synthetic_form');
    $shared = finishedAppUser($this->project, 'Shared access', AppUserScope::Owner);
    $named = finishedAppUser($this->project, 'Named Enumerator');
    wantAccess($named, $form);

    $sent = centralRequestsDuring($this->central, fn () => syncAccess($form));

    expect($sent)->toBe([
        "GET {$this->assignments}",
        "POST {$this->assignments}/{$shared->central_id}",
        "POST {$this->assignments}/{$named->central_id}",
    ])
        ->and($this->central->projectRolesOf($this->project->central_project_id, $shared->central_id))->toBe([])
        ->and($this->central->projectRolesOf($this->project->central_project_id, $named->central_id))->toBe([])
        ->and($this->central->formRolesOf($this->project->central_project_id, 'synthetic_form', $named->central_id))->toBe(['app-user']);
});

it('leaves the record empty when an assignment fails, and the next sync makes it', function () {
    $form = accessForm($this->central, $this->project, 'synthetic_form');
    $named = finishedAppUser($this->project, 'Named Enumerator');
    wantAccess($named, $form);
    $this->central->failNext('POST', "{$this->assignments}/*", 503);

    expect(fn () => syncAccess($form))->toThrow(CentralRequestFailed::class)
        ->and(assignedAt($named, $form))->toBeNull()
        ->and($this->central->requests('POST', "{$this->assignments}/*"))->toHaveCount(1);

    expect(syncAccess($form)->assigned)->toBe([$named->central_id])
        ->and(assignedAt($named, $form))->not->toBeNull();
});

it('refuses an inactive owner before anything is sent', function () {
    $form = accessForm($this->central, $this->project, 'synthetic_form');
    $this->team->update(['archived_at' => now()]);

    $sent = centralRequestsDuring($this->central, fn () => expect(fn () => syncAccess($form))->toThrow(OwnerInactive::class));

    expect($sent)->toBe([]);
});

it('has no transaction open during any request', function () {
    $form = accessForm($this->central, $this->project, 'synthetic_form');
    $kept = finishedAppUser($this->project, 'Kept Enumerator');
    $dropped = finishedAppUser($this->project, 'Dropped Enumerator');
    wantAccess($kept, $form);
    assignOnCentral($this->project, $form, $dropped->central_id);
    $suiteLevel = DB::transactionLevel();
    $levels = [];
    $watch = function () use (&$levels) {
        $levels[] = DB::transactionLevel();
    };
    $this->central
        ->duringNext('GET', $this->assignments, $watch)
        ->duringNext('POST', "{$this->assignments}/*", $watch)
        ->duringNext('DELETE', "{$this->assignments}/*", $watch);

    syncAccess($form);

    expect($levels)->toBe(array_fill(0, 3, $suiteLevel));
});

describe('taking one form away from an app user', function () {
    it('unassigns a published form on ODK Central, then deletes the row', function () {
        $form = accessForm($this->central, $this->project, 'synthetic_form');
        $named = finishedAppUser($this->project, 'Named Enumerator');
        wantAccess($named, $form);
        syncAccess($form);

        $sent = centralRequestsDuring($this->central, fn () => app(FormAccess::class)->withdraw($named, $form));

        expect($sent)->toBe(["DELETE {$this->assignments}/{$named->central_id}"])
            ->and(formsWantedFor($named))->toBe([])
            ->and(assignedOnCentral($this->project, $form))->toBe([]);
    });

    it('keeps the row when ODK Central does not answer the unassignment', function () {
        $form = accessForm($this->central, $this->project, 'synthetic_form');
        $named = finishedAppUser($this->project, 'Named Enumerator');
        wantAccess($named, $form);
        syncAccess($form);
        $this->central->timeOutNext('DELETE', "{$this->assignments}/*");

        expect(fn () => app(FormAccess::class)->withdraw($named, $form))->toThrow(CentralRequestFailed::class)
            ->and(formsWantedFor($named))->toBe([$form->id]);
    });

    it('only deletes the row when there can be no assignment on ODK Central', function (bool $published, bool $finished) {
        $form = accessForm($this->central, $this->project, 'synthetic_form', $published);
        $appUser = $finished ? finishedAppUser($this->project, 'Named Enumerator') : AppUser::factory()->create(['project_id' => $this->project->id]);
        wantAccess($appUser, $form);

        $sent = centralRequestsDuring($this->central, fn () => app(FormAccess::class)->withdraw($appUser, $form));

        expect($sent)->toBe([])
            ->and(formsWantedFor($appUser))->toBe([]);
    })->with([
        'the form is not published' => [false, true],
        'the app user is unfinished' => [true, false],
    ]);
});
