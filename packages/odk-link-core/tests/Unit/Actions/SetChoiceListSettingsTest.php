<?php

/* Section 9.2 and A2: an administrator decides what owners may do with a template's list. */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Actions\SetChoiceListSettings;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

function setListSettings(ChoiceList $list, bool $ownersMayAdd, bool $ownersMayHide, ?Actor $by = null): ChoiceList
{
    return app(SetChoiceListSettings::class)->handle($by ?? Actor::system('package test'), $list, $ownersMayAdd, $ownersMayHide);
}

it('is guarded as a change to choice lists', function () {
    $list = ChoiceList::factory()->create(['template_id' => Template::factory()->ownedBy(Team::factory()->create())->create()->id]);

    expectGuarded(fn (Actor $by) => setListSettings($list, true, false, $by), Ability::ChoiceListsManage, $list, Access::Change);
});

it('sets the two permissions independently', function (bool $ownersMayAdd, bool $ownersMayHide) {
    $list = ChoiceList::factory()->create();
    $other = ChoiceList::factory()->create(['template_id' => $list->template_id]);

    $returned = setListSettings($list, $ownersMayAdd, $ownersMayHide);

    expect($returned->is($list))->toBeTrue()
        ->and($list->refresh()->only(['owners_may_add', 'owners_may_hide']))->toBe(['owners_may_add' => $ownersMayAdd, 'owners_may_hide' => $ownersMayHide])
        ->and($other->refresh()->only(['owners_may_add', 'owners_may_hide']))->toBe(['owners_may_add' => false, 'owners_may_hide' => false]);
})->with([
    'add only' => [true, false],
    'hide only' => [false, true],
    'both' => [true, true],
]);

it('turns a permission off again', function () {
    $list = ChoiceList::factory()->ownersMayAdd()->ownersMayHide()->create();

    setListSettings($list, false, true);

    expect($list->refresh()->only(['owners_may_add', 'owners_may_hide']))->toBe(['owners_may_add' => false, 'owners_may_hide' => true]);
});

it('writes nothing when nothing changes, and marks no form either way', function () {
    $list = ChoiceList::factory()->ownersMayAdd()->create();
    $form = Form::factory()->create(['template_id' => $list->template_id]);
    $this->travel(1)->hours();
    $before = (array) DB::table('odk_choice_lists')->where('id', $list->id)->sole();

    setListSettings($list, true, false);

    expect((array) DB::table('odk_choice_lists')->where('id', $list->id)->sole())->toBe($before);

    setListSettings($list, true, true);

    expect($form->refresh()->stale_since)->toBeNull();
});

it('refuses an owner\'s own list', function () {
    $team = Team::factory()->create();
    $list = ChoiceList::factory()->ownedBy($team)->create();

    expect(fn () => setListSettings($list, true, true))->toThrow(InvalidArgumentException::class)
        ->and($list->refresh()->only(['owners_may_add', 'owners_may_hide']))->toBe(['owners_may_add' => false, 'owners_may_hide' => false]);
});
