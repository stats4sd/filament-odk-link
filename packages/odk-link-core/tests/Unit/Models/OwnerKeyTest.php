<?php

use Illuminate\Database\UniqueConstraintViolationException;
use Stats4sd\OdkLink\Core\Exceptions\OwnerIsImmutable;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\DataMapping;
use Stats4sd\OdkLink\Core\Models\DataTable;
use Stats4sd\OdkLink\Core\Models\Entity;
use Stats4sd\OdkLink\Core\Models\EntityList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\HiddenChoice;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\OwnerLanguage;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Models\Record;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Models\Variable;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

/*
 * L82: the generated owner key through the models. The database side of the same rules is in
 * tests/Schema/OwnerKeyTest.php.
 */

it('reads owner key 0 on a shared row and the owner id on an owned row', function () {
    $owner = Team::factory()->create();

    $sharedTemplate = Template::factory()->shared()->create();
    $ownedTemplate = Template::factory()->ownedBy($owner)->create();

    expect($sharedTemplate->fresh())
        ->owner_id->toBeNull()
        ->owner_key->toBe(0)
        ->and($ownedTemplate->fresh())
        ->owner_id->toBe($owner->getKey())
        ->owner_key->toBe($owner->getKey());
});

it('refuses a second shared module with the same key in one template', function () {
    $module = Module::factory()->create(['key' => 'household']);

    expect(fn () => Module::factory()->create(['template_id' => $module->template_id, 'key' => 'household']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('lets a shared and an owned module with the same key coexist in one template', function () {
    $module = Module::factory()->create(['key' => 'household']);

    $ownedModule = Module::factory()->ownedBy(Team::factory()->create())->create(['template_id' => $module->template_id, 'key' => 'household']);

    expect($ownedModule->exists)->toBeTrue()
        ->and(Module::query()->where('template_id', $module->template_id)->where('key', 'household')->count())->toBe(2);
});

it('refuses the same choice twice with an empty filter key', function () {
    $list = ChoiceList::factory()->create();
    Choice::factory()->create(['choice_list_id' => $list->getKey(), 'name' => 'yes']);

    expect(fn () => Choice::factory()->create(['choice_list_id' => $list->getKey(), 'name' => 'yes']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('lets the same choice name repeat under different filter keys', function () {
    $list = ChoiceList::factory()->create();
    Choice::factory()->filtered('kenya')->create(['choice_list_id' => $list->getKey(), 'name' => 'central']);

    Choice::factory()->filtered('uganda')->create(['choice_list_id' => $list->getKey(), 'name' => 'central']);

    expect($list->choices()->count())->toBe(2);
});

it('refuses to move a row to another owner', function (string $modelClass) {
    $model = $modelClass::factory()->create();
    $ownerBefore = $model->owner_id;
    $otherOwner = Team::factory()->create();

    $model->owner_id = $otherOwner->getKey();

    expect(fn () => $model->save())->toThrow(OwnerIsImmutable::class)
        ->and($model->fresh()->owner_id)->toBe($ownerBefore);
})->with([
    Template::class,
    Module::class,
    ModuleVariant::class,
    ChoiceList::class,
    Choice::class,
    HiddenChoice::class,
    OwnerLanguage::class,
    Text::class,
    Form::class,
    Project::class,
    Operation::class,
    DataTable::class,
    DataMapping::class,
    Variable::class,
    Record::class,
    EntityList::class,
    Entity::class,
]);

it('refuses to make a private template shared', function () {
    $template = Template::factory()->ownedBy(Team::factory()->create())->create();

    expect(fn () => $template->update(['owner_id' => null]))->toThrow(OwnerIsImmutable::class)
        ->and($template->fresh()->owner_id)->not->toBeNull();
});

it('still saves other changes to an owned row', function () {
    $owner = Team::factory()->create();
    $template = Template::factory()->ownedBy($owner)->create();

    $template->update(['title' => 'Household survey', 'owner_id' => (string) $owner->getKey()]);

    expect($template->fresh())
        ->title->toBe('Household survey')
        ->owner_id->toBe($owner->getKey());
});
