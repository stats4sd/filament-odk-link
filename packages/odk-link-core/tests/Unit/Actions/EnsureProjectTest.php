<?php

/*
 * C5 design, sections 2 and 5.3 (L87): the guarded way to give an owner, or the platform, its project on ODK
 * Central. What the provisioner then does is proved in `Unit/Central/ProjectProvisionerTest`.
 */

use Stats4sd\OdkLink\Core\Actions\EnsureProject;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;

beforeEach(function () {
    config()->set('odk-link.odk.platform_project_id', null);
    $this->central = (new FakeOdkCentral)->fake();
});

it('is guarded as a change to the deployed forms of the owner', function () {
    $team = Team::factory()->create();
    $project = Project::factory()->create(['owner_id' => $team->id]);

    expectGuarded(
        fn (Actor $by) => app(EnsureProject::class)->handle($by, $team->fresh()),
        Ability::FormsDeploy,
        $project,
        Access::Change,
    );

    expect($project->refresh()->central_project_id)->toBeInt()
        ->and($this->central->requests('POST', '/projects'))->toHaveCount(1);
});

it('is guarded as a change to templates, at platform scope, for the platform\'s project', function () {
    expectGuarded(
        fn (Actor $by) => app(EnsureProject::class)->handle($by),
        Ability::TemplatesManage,
        Template::factory()->create(),
        Access::Change,
    );

    expect(Project::query()->where('owner_key', 0)->sole()->central_project_id)->toBeInt();
});

it('does not let a user who may deploy for one owner make the platform\'s project, or the reverse', function () {
    $team = Team::factory()->create();
    $teamUser = User::create(['name' => 'Team user']);
    $templateManager = User::create(['name' => 'Template manager']);
    GrantTable::install()
        ->grant($teamUser, Ability::FormsDeploy, Access::Change, $team)
        ->grant($teamUser, Ability::TemplatesManage, Access::Change, $team)
        ->grant($templateManager, Ability::TemplatesManage, Access::Change);

    expect(fn () => app(EnsureProject::class)->handle(Actor::user($teamUser)))->toThrow(AccessDenied::class)
        ->and(fn () => app(EnsureProject::class)->handle(Actor::user($templateManager), $team))->toThrow(AccessDenied::class)
        ->and($this->central->requests())->toBe([])
        ->and(Project::query()->count())->toBe(0);
});

it('returns the project it made, and the same one when asked again', function () {
    $team = Team::factory()->create();

    $first = app(EnsureProject::class)->handle(Actor::system('package test'), $team);
    $second = app(EnsureProject::class)->handle(Actor::system('package test'), $team);

    expect($first->owner_id)->toBe($team->id)
        ->and($second->is($first))->toBeTrue()
        ->and($this->central->requests('POST', '/projects'))->toHaveCount(1);
});
