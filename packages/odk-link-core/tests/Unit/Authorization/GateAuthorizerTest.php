<?php

use Illuminate\Support\Facades\Gate;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\AccessRequest;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Authorization\GateAuthorizer;
use Stats4sd\OdkLink\Core\Contracts\OdkLinkAuthorizer;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Tests\Models\User;

/*
 * D27–28: the adapter to Laravel's gate is opt-in. The last two tests show why it is not the default.
 */

function useGateAuthorizer(): void
{
    config()->set('odk-link.contracts.authorizer', GateAuthorizer::class);
}

it('is selected by naming it in the config', function () {
    useGateAuthorizer();

    expect(app(OdkLinkAuthorizer::class))->toBeInstanceOf(GateAuthorizer::class);
});

it('denies when the host has defined no gate for the ability', function (Ability $ability, Access $access) {
    useGateAuthorizer();
    $actor = Actor::user(User::create(['name' => 'Wanjiru']));
    $form = Form::factory()->create();

    expect(app(AccessGate::class)->allows($actor, $ability, $access))->toBeFalse()
        ->and(app(AccessGate::class)->allows($actor, $ability, $access, $form))->toBeFalse();
})->with(Ability::cases())->with(Access::cases());

it('passes the request to the gate named after the ability, which decides', function () {
    useGateAuthorizer();
    $user = User::create(['name' => 'Wanjiru']);
    $ownForm = Form::factory()->create();
    $otherForm = Form::factory()->create();
    $received = [];

    Gate::define('odk-link.forms.deploy', function (User $gateUser, AccessRequest $request) use (&$received, $ownForm) {
        $received[] = [$gateUser->getKey(), $request];

        return $request->access === Access::View && $request->owner?->is($ownForm->owner);
    });

    $gate = app(AccessGate::class);

    expect($gate->allows(Actor::user($user), Ability::FormsDeploy, Access::View, $ownForm))->toBeTrue()
        ->and($gate->allows(Actor::user($user), Ability::FormsDeploy, Access::Change, $ownForm))->toBeFalse()
        ->and($gate->allows(Actor::user($user), Ability::FormsDeploy, Access::View, $otherForm))->toBeFalse()
        ->and($gate->allows(Actor::user($user), Ability::FormsPublish, Access::View, $ownForm))->toBeFalse()
        ->and($received)->toHaveCount(3)
        ->and($received[0][0])->toBe($user->getKey())
        ->and($received[0][1]->subject)->toBe($ownForm)
        ->and($received[0][1]->ability)->toBe(Ability::FormsDeploy);
});

it('lets a blanket Gate::before grant changes to every owner\'s content, which is why it is opt-in', function () {
    useGateAuthorizer();
    Gate::before(fn () => true);
    $superAdmin = Actor::user(User::create(['name' => 'Super admin']));
    $teamForm = Form::factory()->create();

    expect(app(AccessGate::class)->allows($superAdmin, Ability::FormsDeploy, Access::Change, $teamForm))->toBeTrue();
});

it('grants nothing through a blanket Gate::before with the default authoriser', function () {
    Gate::before(fn () => true);
    $superAdmin = Actor::user(User::create(['name' => 'Super admin']));
    $teamForm = Form::factory()->create();

    expect(app(AccessGate::class)->allows($superAdmin, Ability::FormsDeploy, Access::Change, $teamForm))->toBeFalse()
        ->and(app(AccessGate::class)->allows($superAdmin, Ability::TemplatesManage, Access::View))->toBeFalse();
});
