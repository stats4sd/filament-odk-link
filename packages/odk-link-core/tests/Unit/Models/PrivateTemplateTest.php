<?php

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

/*
 * L82: an empty owner on a child row means "part of the parent", not "shared". Visibility is decided at the
 * top-level ancestor. The gate half of this proof (another team is denied each descendant) lands with the
 * authoriser in C2b.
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
