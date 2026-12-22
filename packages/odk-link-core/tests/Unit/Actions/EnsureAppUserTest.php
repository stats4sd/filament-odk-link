<?php

/*
 * C5 design, sections 2 and 6.3: the guarded way to give an owner its shared app user. What the provisioner
 * then does is proved in `Unit/Central/AppUserProvisionerTest`.
 */

use Stats4sd\OdkLink\Core\Actions\EnsureAppUser;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\AppUserScope;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;

beforeEach(function () {
    config()->set('odk-link.odk.platform_project_id', null);
    $this->central = (new FakeOdkCentral)->fake();
    $this->team = Team::factory()->create();
});

it('is guarded as a change to the app users of the owner', function () {
    $project = Project::factory()->create(['owner_id' => $this->team->id]);

    expectGuarded(
        fn (Actor $by) => app(EnsureAppUser::class)->handle($by, $this->team->fresh()),
        Ability::AppUsersManage,
        $project,
        Access::Change,
    );

    expect(AppUser::query()->sole()->central_id)->toBeInt()
        ->and($this->central->requests('POST', '/projects/*/app-users'))->toHaveCount(1);
});

it('does not let a user who may only view the owner\'s app users make one', function () {
    $viewer = User::create(['name' => 'Viewing admin']);
    GrantTable::install()->grant($viewer, Ability::AppUsersManage, Access::View, $this->team);

    expect(fn () => app(EnsureAppUser::class)->handle(Actor::user($viewer), $this->team))->toThrow(AccessDenied::class)
        ->and($this->central->requests())->toBe([])
        ->and(AppUser::query()->count())->toBe(0);
});

it('returns the owner\'s shared app user, and the same one when asked again', function () {
    $first = app(EnsureAppUser::class)->handle(accessActor(), $this->team);
    $second = app(EnsureAppUser::class)->handle(accessActor(), $this->team);

    expect($first->scope)->toBe(AppUserScope::Owner)
        ->and($first->ownerId())->toBe($this->team->id)
        ->and($second->is($first))->toBeTrue()
        ->and($this->central->requests('POST', '/projects/*/app-users'))->toHaveCount(1);
});

it('gives each owner its own shared app user, in its own project', function () {
    $other = Team::factory()->create();

    $first = app(EnsureAppUser::class)->handle(accessActor(), $this->team);
    $second = app(EnsureAppUser::class)->handle(accessActor(), $other);

    expect($second->project_id)->not->toBe($first->project_id)
        ->and($second->ownerId())->toBe($other->id)
        ->and(AppUser::query()->count())->toBe(2);
});
