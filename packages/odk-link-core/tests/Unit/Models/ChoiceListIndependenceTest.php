<?php

use Illuminate\Database\UniqueConstraintViolationException;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Template;

/* D6 / L82: lists with the same name in two templates are two lists. */

it('keeps same-named lists of two templates as separate rows with separate choices', function () {
    $householdList = ChoiceList::factory()->create(['list_name' => 'yes_no']);
    $farmList = ChoiceList::factory()->create(['list_name' => 'yes_no']);

    Choice::factory()->create(['choice_list_id' => $householdList->getKey(), 'name' => 'yes']);
    Choice::factory()->create(['choice_list_id' => $householdList->getKey(), 'name' => 'no']);
    Choice::factory()->create(['choice_list_id' => $farmList->getKey(), 'name' => 'yes']);

    expect($householdList->template_id)->not->toBe($farmList->template_id)
        ->and($householdList->choices()->pluck('name')->all())->toEqualCanonicalizing(['yes', 'no'])
        ->and($farmList->choices()->pluck('name')->all())->toBe(['yes']);
});

it('leaves the other template\'s list alone when one list changes', function () {
    $householdList = ChoiceList::factory()->create(['list_name' => 'yes_no']);
    $farmList = ChoiceList::factory()->create(['list_name' => 'yes_no']);
    $householdChoice = Choice::factory()->create(['choice_list_id' => $householdList->getKey(), 'name' => 'yes']);
    $farmChoice = Choice::factory()->create(['choice_list_id' => $farmList->getKey(), 'name' => 'yes']);

    $householdList->update(['owners_may_add' => true]);
    $householdChoice->update(['name' => 'oui', 'retired_at' => now()]);

    expect($farmList->fresh())->owners_may_add->toBeFalse()
        ->and($farmChoice->fresh())
        ->name->toBe('yes')
        ->retired_at->toBeNull();
});

it('refuses the same list name twice in one template', function () {
    $template = Template::factory()->create();
    ChoiceList::factory()->create(['template_id' => $template->getKey(), 'list_name' => 'yes_no']);

    expect(fn () => ChoiceList::factory()->create(['template_id' => $template->getKey(), 'list_name' => 'yes_no']))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and($template->choiceLists()->count())->toBe(1);
});

it('treats list names that differ only in case as two lists', function () {
    $template = Template::factory()->create();
    ChoiceList::factory()->create(['template_id' => $template->getKey(), 'list_name' => 'yes_no']);

    ChoiceList::factory()->create(['template_id' => $template->getKey(), 'list_name' => 'Yes_No']);

    expect($template->choiceLists()->count())->toBe(2);
});
