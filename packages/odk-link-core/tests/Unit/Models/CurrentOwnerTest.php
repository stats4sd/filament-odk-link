<?php

/**
 * P4, F13 / L82: there is no ambient owner. The first test is the C2b replacement for the removed owner scopes.
 * The skipped bodies document the expected behaviour of code removed in C2a.
 */

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Contracts\CurrentOwnerResolver;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\OdkLink\Traits\HasXlsforms;
use Stats4sd\OdkLink\Core\Models\OdkLink\Xlsform;
use Stats4sd\OdkLink\Core\Models\Submission as NewSubmission;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Services\HelperService;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;

/** Implemented the removed CurrentOwnerResolver contract. */
class SwitchingOwnerResolver
{
    public (Model & FormOwner) | null $owner = null;

    public function current(): (Model & FormOwner) | null
    {
        return $this->owner;
    }
}

/** Implemented FormOwner through the removed HasXlsforms trait. */
class OtherHostOwner extends Model {}

it('keeps forms submissions and owner choices isolated across sequential owners with no ambient owner', function () {
    $first = Team::factory()->create();
    $second = Team::factory()->create();
    $list = ChoiceList::factory()->create(['template_id' => Template::factory()->shared()]);
    $sharedChoice = Choice::factory()->create(['choice_list_id' => $list->getKey()]);
    $rowsOf = fn (Team $owner) => [
        Form::factory()->ownedBy($owner)->create(),
        NewSubmission::factory()->create(['form_id' => Form::factory()->ownedBy($owner)]),
        Choice::factory()->ownedBy($owner)->create(['choice_list_id' => $list->getKey()]),
    ];
    $rows = [$first->getKey() => $rowsOf($first), $second->getKey() => $rowsOf($second)];

    $grants = GrantTable::install();
    $memberOfFirst = User::create(['name' => 'Member of the first team']);
    $grants->grant($memberOfFirst, null, [Access::View, Access::Change], $first);
    $gate = app(AccessGate::class);
    $actor = Actor::user($memberOfFirst);

    // The same actor, asked about each owner in turn and back again: every answer follows the row, not the previous call.
    foreach ([$first, $second, $first] as $owner) {
        foreach ($rows[$owner->getKey()] as $row) {
            expect($gate->allows($actor, Ability::SubmissionsView, Access::View, $row->fresh()))->toBe($owner->is($first))
                ->and($gate->allows($actor, Ability::OwnerChoicesManage, Access::Change, $row->fresh()))->toBe($owner->is($first));
        }
    }

    expect($gate->allows($actor, Ability::ChoiceListsManage, Access::View, $sharedChoice))->toBeFalse()
        ->and($gate->allows($actor, Ability::OwnerChoicesManage, Access::Change, $sharedChoice, $first))->toBeTrue()
        ->and($gate->allows($actor, Ability::OwnerChoicesManage, Access::Change, $sharedChoice, $second))->toBeFalse();
});

it('rejects a custom resolver returning an unrelated owner class with the same key', function () {
    $resolver = new SwitchingOwnerResolver;
    $resolver->owner = new OtherHostOwner;
    $resolver->owner->id = Team::factory()->create()->id;
    app()->instance(CurrentOwnerResolver::class, $resolver);
    expect(fn () => HelperService::getCurrentOwner())->toThrow(InvalidArgumentException::class, 'models.form_owner');
    expect(fn () => Xlsform::count())->toThrow(InvalidArgumentException::class, 'models.form_owner');
})->skip(retireWithApproval('P4', 'CurrentOwnerResolver is removed with no replacement; ConfiguredModels::validateOwner stays covered in ConfiguredIntegrationTest'));

it('makes locales editable only by a selected creator and preserves no-owner status', function () {
    $resolver = new SwitchingOwnerResolver;
    app()->instance(CurrentOwnerResolver::class, $resolver);
    $locale = makeLocale();
    $first = Team::factory()->create();
    $second = Team::factory()->create();
    expect($locale->is_editable)->toBeFalse()->and($locale->status)->toBe('Ready for use');
    $locale->setRelation('creator', $first);
    expect($locale->is_editable)->toBeFalse();
    $resolver->owner = $first;
    expect($locale->is_editable)->toBeTrue()->and($locale->status)->toBe('Ready for use');
    $resolver->owner = $second;
    expect($locale->is_editable)->toBeFalse();
})->skip(retireWithApproval('D19 / L70', 'the locale layer is removed and L70 is retired'));
