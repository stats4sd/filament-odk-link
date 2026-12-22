<?php

/*
 * C5 design, sections 2 and 6.3: the forms an enumerator's app user reaches are set to exactly the list given.
 * ODK Central loses an assignment before the platform forgets it, and gains one after the platform recorded it.
 */

use Stats4sd\OdkLink\Core\Actions\SetAppUserForms;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\AppUserScope;
use Stats4sd\OdkLink\Core\Exceptions\AppUserRefused;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\AppUserForm;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

/** @param  array<Form>  $forms */
function setAppUserForms(AppUser $appUser, array $forms): AppUser
{
    return app(SetAppUserForms::class)->handle(accessActor(), $appUser, $forms);
}

beforeEach(function () {
    config()->set('odk-link.odk.platform_project_id', null);
    $this->central = (new FakeOdkCentral)->fake();
    $this->team = Team::factory()->create();
    $this->project = projectOnCentral($this->team);
});

it('is guarded as a change to the app user', function () {
    $appUser = finishedAppUser($this->project);
    $form = accessForm($this->central, $this->project, 'synthetic_form');

    expectGuarded(
        fn (Actor $by) => app(SetAppUserForms::class)->handle($by, $appUser, [$form]),
        Ability::AppUsersManage,
        $appUser,
        Access::Change,
    );

    expect(formsWantedFor($appUser))->toBe([$form->id]);
});

it('adds the forms that are new and assigns the published ones', function () {
    $appUser = finishedAppUser($this->project);
    $published = accessForm($this->central, $this->project, 'published_form');
    $unpublished = accessForm($this->central, $this->project, 'unpublished_form', published: false);

    $sent = centralRequestsDuring($this->central, function () use (&$returned, $appUser, $published, $unpublished) {
        $returned = setAppUserForms($appUser, [$published, $unpublished]);
    });

    $assignments = "/projects/{$this->project->central_project_id}/forms/published_form/assignments/app-user";

    expect($returned->is($appUser))->toBeTrue()
        ->and(formsWantedFor($appUser))->toBe([$published->id, $unpublished->id])
        ->and($sent)->toBe(["GET {$assignments}", "POST {$assignments}/{$appUser->central_id}"])
        ->and(assignedOnCentral($this->project, $published))->toBe([$appUser->central_id])
        ->and(AppUserForm::query()->where('form_id', $published->id)->value('central_assigned_at'))->not->toBeNull()
        ->and(AppUserForm::query()->where('form_id', $unpublished->id)->value('central_assigned_at'))->toBeNull();
});

it('takes away the forms that are no longer named: unassigned on ODK Central first, then forgotten', function () {
    $appUser = finishedAppUser($this->project);
    $kept = accessForm($this->central, $this->project, 'kept_form');
    $removed = accessForm($this->central, $this->project, 'removed_form');
    $removedUnpublished = accessForm($this->central, $this->project, 'removed_unpublished_form', published: false);
    setAppUserForms($appUser, [$kept, $removed, $removedUnpublished]);

    $sent = centralRequestsDuring($this->central, fn () => setAppUserForms($appUser, [$kept]));

    expect($sent)->toBe(["DELETE /projects/{$this->project->central_project_id}/forms/removed_form/assignments/app-user/{$appUser->central_id}"])
        ->and(formsWantedFor($appUser))->toBe([$kept->id])
        ->and(assignedOnCentral($this->project, $removed))->toBe([])
        ->and(assignedOnCentral($this->project, $kept))->toBe([$appUser->central_id]);
});

it('keeps a form it could not unassign on ODK Central, and the same call again finishes', function () {
    $appUser = finishedAppUser($this->project);
    $form = accessForm($this->central, $this->project, 'synthetic_form');
    setAppUserForms($appUser, [$form]);
    $this->central->failNext('DELETE', '/projects/*/forms/synthetic_form/assignments/app-user/*', 503);

    expect(fn () => setAppUserForms($appUser, []))->toThrow(CentralRequestFailed::class)
        ->and(formsWantedFor($appUser))->toBe([$form->id])
        ->and(assignedOnCentral($this->project, $form))->toBe([$appUser->central_id]);

    setAppUserForms($appUser, []);

    expect(formsWantedFor($appUser))->toBe([])
        ->and(assignedOnCentral($this->project, $form))->toBe([]);
});

it('sends nothing and writes nothing for the list the app user already has', function () {
    $appUser = finishedAppUser($this->project);
    $form = accessForm($this->central, $this->project, 'synthetic_form');
    setAppUserForms($appUser, [$form]);
    $this->travel(5)->minutes();
    $before = AppUserForm::query()->get()->toArray();

    $sent = centralRequestsDuring($this->central, fn () => setAppUserForms($appUser, [$form, $form]));

    expect($sent)->toBe([])
        ->and(AppUserForm::query()->get()->toArray())->toBe($before)
        ->and($appUser->fresh()->updated_at->equalTo($appUser->updated_at))->toBeTrue();
});

it('records the forms of an unfinished app user without asking ODK Central to assign it', function () {
    $appUser = AppUser::factory()->create(['project_id' => $this->project->id]);
    $form = accessForm($this->central, $this->project, 'synthetic_form');

    setAppUserForms($appUser, [$form]);

    expect(formsWantedFor($appUser))->toBe([$form->id])
        ->and(assignedOnCentral($this->project, $form))->toBe([])
        ->and($this->central->requests('POST', '/projects/*/forms/*/assignments/*'))->toBe([]);
});

it('refuses the shared app user, whose forms are every form of its owner', function () {
    $shared = finishedAppUser($this->project, 'Shared access', AppUserScope::Owner);
    $form = accessForm($this->central, $this->project, 'synthetic_form');

    $sent = centralRequestsDuring($this->central, fn () => expect(fn () => setAppUserForms($shared, [$form]))
        ->toThrow(fn (AppUserRefused $refused) => expect($refused->reason())->toBe('shared_has_every_form')));

    expect($sent)->toBe([])
        ->and(formsWantedFor($shared))->toBe([]);
});

it('refuses a revoked app user', function () {
    $appUser = finishedAppUser($this->project);
    $appUser->forceFill(['revoked_at' => now(), 'token' => null])->save();
    $form = accessForm($this->central, $this->project, 'synthetic_form');

    $sent = centralRequestsDuring($this->central, fn () => expect(fn () => setAppUserForms($appUser, [$form]))
        ->toThrow(fn (AppUserRefused $refused) => expect($refused->reason())->toBe('revoked')));

    expect($sent)->toBe([])
        ->and(formsWantedFor($appUser))->toBe([]);
});

it('refuses a form that is another owner\'s, and changes nothing', function () {
    $appUser = finishedAppUser($this->project);
    $own = accessForm($this->central, $this->project, 'synthetic_form');
    setAppUserForms($appUser, [$own]);
    $otherOwners = Form::factory()->create();

    $sent = centralRequestsDuring($this->central, fn () => expect(fn () => setAppUserForms($appUser, [$otherOwners]))->toThrow(OwnerMismatch::class));

    expect($sent)->toBe([])
        ->and(formsWantedFor($appUser))->toBe([$own->id]);
});

it('refuses an app user that no longer exists', function () {
    $appUser = finishedAppUser($this->project);
    $appUser->delete();

    expect(fn () => setAppUserForms($appUser, []))->toThrow(OwnerMismatch::class);
});
