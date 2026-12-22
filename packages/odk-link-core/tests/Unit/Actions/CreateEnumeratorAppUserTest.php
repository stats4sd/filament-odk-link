<?php

/*
 * C5 design, sections 2 and 6.3: the guarded way to make an enumerator's app user. The action authorises,
 * checks the display name and that every form is the owner's; `Unit/Central/AppUserProvisionerTest` proves
 * what is then made.
 */

use Stats4sd\OdkLink\Core\Actions\CreateEnumeratorAppUser;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\AppUserScope;
use Stats4sd\OdkLink\Core\Exceptions\AppUserRefused;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

/** @param  array<Form>  $forms */
function createEnumerator(Team $team, string $displayName, array $forms = []): AppUser
{
    return app(CreateEnumeratorAppUser::class)->handle(accessActor(), $team, $displayName, $forms);
}

beforeEach(function () {
    config()->set('odk-link.odk.platform_project_id', null);
    $this->central = (new FakeOdkCentral)->fake();
    $this->team = Team::factory()->create();
});

it('is guarded as a change to the app users of the owner', function () {
    $project = Project::factory()->create(['owner_id' => $this->team->id]);

    expectGuarded(
        fn (Actor $by) => app(CreateEnumeratorAppUser::class)->handle($by, $this->team->fresh(), 'Synthetic Enumerator'),
        Ability::AppUsersManage,
        $project,
        Access::Change,
    );

    expect(AppUser::query()->sole()->display_name)->toBe('Synthetic Enumerator');
});

it('creates an enumerator\'s app user for the named forms, with the name trimmed', function () {
    $project = projectOnCentral($this->team);
    $form = accessForm($this->central, $project, 'synthetic_form');

    $appUser = createEnumerator($this->team, '  Synthetic Enumerator ', [$form, $form]);

    expect($appUser->scope)->toBe(AppUserScope::Enumerator)
        ->and($appUser->display_name)->toBe('Synthetic Enumerator')
        ->and($appUser->central_id)->toBeInt()
        ->and(formsWantedFor($appUser))->toBe([$form->id])
        ->and(assignedOnCentral($project, $form))->toBe([$appUser->central_id]);
});

it('accepts a display name of 255 characters', function () {
    expect(createEnumerator($this->team, str_repeat('é', 255))->central_id)->toBeInt();
});

it('refuses a display name that is blank or longer than 255 characters, before anything is sent', function (string $displayName) {
    expect(fn () => createEnumerator($this->team, $displayName))
        ->toThrow(fn (AppUserRefused $refused) => expect($refused->reason())->toBe('display_name_invalid'))
        ->and($this->central->requests())->toBe([])
        ->and(AppUser::query()->count())->toBe(0);
})->with([
    'blank' => [''],
    'only spaces' => ['   '],
    '256 characters' => [str_repeat('a', 256)],
]);

it('refuses a display name a live app user of the project already has', function () {
    createEnumerator($this->team, 'Synthetic Enumerator');

    expect(fn () => createEnumerator($this->team, ' Synthetic Enumerator'))
        ->toThrow(fn (AppUserRefused $refused) => expect($refused->reason())->toBe('display_name_taken'))
        ->and(AppUser::query()->count())->toBe(1)
        ->and($this->central->requests('POST', '/projects/*/app-users'))->toHaveCount(1);
});

it('refuses a form that is another owner\'s or is gone, before anything is sent', function (Closure $form) {
    $own = Form::factory()->create(['owner_id' => $this->team->id]);

    expect(fn () => createEnumerator($this->team, 'Synthetic Enumerator', [$own, $form()]))->toThrow(OwnerMismatch::class)
        ->and($this->central->requests())->toBe([])
        ->and(AppUser::query()->count())->toBe(0);
})->with([
    'another owner\'s form' => [fn () => Form::factory()->create()],
    'a form that was deleted' => [fn () => tap(Form::factory()->create(), fn (Form $form) => $form->delete())],
    'a form the caller relabelled as the owner\'s' => [fn () => tap(Form::factory()->create(), fn (Form $form) => $form->setRawAttributes([...$form->getAttributes(), 'owner_id' => test()->team->id]))],
]);
