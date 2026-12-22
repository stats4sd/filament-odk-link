<?php

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\DataTable;
use Stats4sd\OdkLink\Core\Models\EntityList;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;

/*
 * L82: an empty owner on a child row means "part of the parent", not "shared". Visibility is decided at the
 * top-level ancestor, and the access gate derives the same owner from each descendant.
 */

it('finds the owner of a private template from rows that carry no owner of their own', function () {
    $owner = Team::factory()->create();
    $template = Template::factory()->ownedBy($owner)->create();
    $module = Module::factory()->create(['template_id' => $template->getKey()]);
    $variant = ModuleVariant::factory()->create(['module_id' => $module->getKey()]);
    $row = SurveyRow::factory()->create(['module_variant_id' => $variant->getKey()]);
    $list = ChoiceList::factory()->create(['template_id' => $template->getKey()]);
    $choice = Choice::factory()->create(['choice_list_id' => $list->getKey()]);
    $rowText = Text::factory()->forItem($row)->create();
    $choiceText = Text::factory()->forItem($choice)->create();

    expect([$module->owner_id, $variant->owner_id, $list->owner_id, $choice->owner_id, $rowText->owner_id, $choiceText->owner_id])
        ->each->toBeNull()
        ->and($row->fresh()->ownerId())->toBe($owner->getKey())
        ->and($choice->fresh()->ownerId())->toBe($owner->getKey())
        ->and($rowText->fresh()->ownerId())->toBe($owner->getKey())
        ->and($choiceText->fresh()->ownerId())->toBe($owner->getKey());
});

it('denies another team each descendant of a private template, although the rows carry no owner', function (string $descendant, Ability $ability, Access $access) {
    $owner = Team::factory()->create();
    $otherOwner = Team::factory()->create();
    $template = Template::factory()->ownedBy($owner)->create();
    $variant = ModuleVariant::factory()->create(['module_id' => Module::factory()->create(['template_id' => $template->getKey()])]);
    $row = SurveyRow::factory()->create(['module_variant_id' => $variant->getKey()]);
    $choice = Choice::factory()->create(['choice_list_id' => ChoiceList::factory()->create(['template_id' => $template->getKey()])]);
    $subject = match ($descendant) {
        'row' => $row,
        'choice' => $choice,
        'text of a row' => Text::factory()->forItem($row)->create(),
        'text of a choice' => Text::factory()->forItem($choice)->create(),
    };

    $grants = GrantTable::install();
    $member = User::create(['name' => 'Member of the owning team']);
    $otherTeamMember = User::create(['name' => 'Member of another team']);
    $platformAdmin = User::create(['name' => 'Platform admin']);
    $grants->grant($member, null, [Access::View, Access::Change], $owner);
    $grants->grant($otherTeamMember, null, [Access::View, Access::Change], $otherOwner);
    $grants->grant($platformAdmin, null, [Access::View, Access::Change]);
    $gate = app(AccessGate::class);

    expect($subject->fresh()->getAttribute('owner_id'))->toBeNull()
        ->and($gate->allows(Actor::user($member), $ability, $access, $subject->fresh()))->toBeTrue()
        ->and($gate->allows(Actor::user($otherTeamMember), $ability, $access, $subject->fresh()))->toBeFalse()
        ->and($gate->allows(Actor::user($platformAdmin), $ability, $access, $subject->fresh()))->toBeFalse();

    expect(fn () => $gate->authorize(Actor::user($otherTeamMember), $ability, $access, $subject->fresh(), $otherOwner))->toThrow(OwnerMismatch::class);
})->with([
    'a row' => ['row', Ability::TemplatesManage],
    'a choice' => ['choice', Ability::ChoiceListsManage],
    'a text of a row' => ['text of a row', Ability::TextsManage],
    'a text of a choice' => ['text of a choice', Ability::TextsManage],
])->with(Access::cases());

it('reports no governing owner for the content of a shared template', function () {
    $row = SurveyRow::factory()->create();
    $text = Text::factory()->forItem($row)->create();

    expect($row->ownerId())->toBeNull()
        ->and($text->ownerId())->toBeNull();
});

it('reports the owner of an owner\'s own text on shared template content', function () {
    $owner = Team::factory()->create();
    $row = SurveyRow::factory()->create();

    $ownerText = Text::factory()->forItem($row)->ownedBy($owner)->create();

    expect($ownerText->fresh()->ownerId())->toBe($owner->getKey());
});

it('shows a top-level row to its owner and shared rows to everyone', function (string $modelClass) {
    $owner = Team::factory()->create();
    $otherOwner = Team::factory()->create();
    $private = $modelClass::factory()->ownedBy($owner)->create();
    $shared = $modelClass::factory()->shared()->create();

    expect($modelClass::query()->visibleTo($owner)->pluck('id')->all())->toEqualCanonicalizing([$private->getKey(), $shared->getKey()])
        ->and($modelClass::query()->visibleTo($otherOwner)->pluck('id')->all())->toBe([$shared->getKey()])
        ->and($modelClass::query()->visibleTo($otherOwner->getKey())->pluck('id')->all())->toBe([$shared->getKey()])
        ->and($modelClass::query()->visibleTo(null)->pluck('id')->all())->toBe([$shared->getKey()]);
})->with([Template::class, DataTable::class, EntityList::class]);

it('keeps the visibility condition grouped when it is combined with another condition', function () {
    $owner = Team::factory()->create();
    Template::factory()->ownedBy($owner)->withdrawn()->create();
    $current = Template::factory()->ownedBy($owner)->create();
    Template::factory()->shared()->withdrawn()->create();

    $visibleAndCurrent = Template::query()->whereNull('withdrawn_at')->visibleTo($owner)->pluck('id')->all();

    expect($visibleAndCurrent)->toBe([$current->getKey()]);
});

it('refuses a model that is not the configured owner as the viewer', function () {
    $user = User::create(['name' => 'Wanjiru']);

    expect(fn () => Template::query()->visibleTo($user)->get())->toThrow(InvalidArgumentException::class);
});
