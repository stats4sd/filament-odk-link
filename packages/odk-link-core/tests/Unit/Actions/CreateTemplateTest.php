<?php

/* U28 and section 7.1: a template starts empty, and its Central form id owes nothing to its title or to any workbook. */

use Stats4sd\OdkLink\Core\Actions\CreateTemplate;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;

it('is guarded as a change to templates at platform scope', function () {
    expectGuarded(
        fn (Actor $by) => app(CreateTemplate::class)->handle($by, 'Household survey'),
        Ability::TemplatesManage,
        Template::factory()->create(),
        Access::Change,
    );
});

it('is guarded as a change to the templates of the owner it names', function () {
    $team = Team::factory()->create();

    expectGuarded(
        fn (Actor $by) => app(CreateTemplate::class)->handle($by, 'Household survey', $team->fresh()),
        Ability::TemplatesManage,
        Template::factory()->ownedBy($team)->create(),
        Access::Change,
    );
});

it('does not let a platform-wide grant create a private template, nor an owner\'s grant a shared one', function () {
    $team = Team::factory()->create();
    $platformUser = User::create(['name' => 'Platform user']);
    $teamUser = User::create(['name' => 'Team user']);
    GrantTable::install()
        ->grant($platformUser, Ability::TemplatesManage, Access::Change)
        ->grant($teamUser, Ability::TemplatesManage, Access::Change, $team);

    expect(fn () => app(CreateTemplate::class)->handle(Actor::user($platformUser), 'Survey', $team))->toThrow(AccessDenied::class)
        ->and(fn () => app(CreateTemplate::class)->handle(Actor::user($teamUser), 'Survey'))->toThrow(AccessDenied::class)
        ->and(Template::query()->count())->toBe(0);
});

it('creates an empty template, shared or private', function () {
    $team = Team::factory()->create();

    $shared = app(CreateTemplate::class)->handle(Actor::system('test'), '  Household survey  ');
    $private = app(CreateTemplate::class)->handle(Actor::system('test'), 'Household survey', $team);

    expect($shared->refresh()->only(['title', 'owner_id', 'settings', 'default_language_id', 'current_revision_id', 'withdrawn_at']))
        ->toBe(['title' => 'Household survey', 'owner_id' => null, 'settings' => [], 'default_language_id' => null, 'current_revision_id' => null, 'withdrawn_at' => null])
        ->and($private->owner_id)->toBe($team->id)
        ->and($shared->revisions()->count() + $shared->modules()->count())->toBe(0);
});

it('gives two templates of one title different Central form ids that owe nothing to the title', function () {
    $first = app(CreateTemplate::class)->handle(Actor::system('test'), 'Household survey');
    $second = app(CreateTemplate::class)->handle(Actor::system('test'), 'Household survey');

    expect($first->central_form_id)->toMatch('/^tpl_[0-9a-z]{26}$/')
        ->and($second->central_form_id)->toMatch('/^tpl_[0-9a-z]{26}$/')
        ->and($first->central_form_id)->not->toBe($second->central_form_id)
        ->and($first->central_form_id)->not->toContain('household');
});

it('refuses an empty title and one that is too long', function (string $title) {
    expect(fn () => app(CreateTemplate::class)->handle(Actor::system('test'), $title))->toThrow(InvalidArgumentException::class)
        ->and(Template::query()->count())->toBe(0);
})->with(['empty' => [''], 'spaces' => ['   '], '256 characters' => [str_repeat('a', 256)]]);
