<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Authorization\DenyAllAuthorizer;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Contracts\OdkLinkAuthorizer;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Tests\Models\Note;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;

/*
 * L82, D27: nothing is allowed until the host grants it, the owner is derived from the row and never
 * trusted from the caller, and an inactive owner can be viewed and no longer changed.
 */

function gate(): AccessGate
{
    return app(AccessGate::class);
}

function platformUser(string $name = 'Wanjiru'): User
{
    return User::create(['name' => $name]);
}

it('denies every ability by default, at platform scope and for an owner', function (Ability $ability, Access $access) {
    $actor = Actor::user(platformUser());
    $form = Form::factory()->create();

    expect(app(OdkLinkAuthorizer::class))->toBeInstanceOf(DenyAllAuthorizer::class)
        ->and(gate()->allows($actor, $ability, $access))->toBeFalse()
        ->and(gate()->allows($actor, $ability, $access, $form))->toBeFalse()
        ->and(gate()->allows($actor, $ability, $access, owner: $form->owner))->toBeFalse();

    expect(fn () => gate()->authorize($actor, $ability, $access, $form))->toThrow(AccessDenied::class);
})->with(Ability::cases())->with(Access::cases());

it('answers an uncaught denial with a 403', function () {
    $exception = AccessDenied::to(Ability::FormsDeploy, Access::Change);

    expect($exception)->toBeInstanceOf(AuthorizationException::class)
        ->and(new OwnerMismatch)->toBeInstanceOf(AccessDenied::class)
        ->and(new OwnerInactive)->toBeInstanceOf(AccessDenied::class);
});

it('allows the system actor without asking the host', function (Access $access) {
    $grants = GrantTable::install();
    $form = Form::factory()->create();

    gate()->authorize(Actor::system('scheduled pull'), Ability::SubmissionsView, $access, $form);

    expect(gate()->allows(Actor::system('scheduled pull'), Ability::TemplatesManage, $access))->toBeTrue()
        ->and($grants->requests)->toBe([]);
})->with(Access::cases());

it('refuses a system actor with no stated reason', function () {
    expect(fn () => Actor::system(' '))->toThrow(InvalidArgumentException::class);
});

it('asks the host about the owner derived from the row', function () {
    $grants = GrantTable::install();
    $user = platformUser();
    $form = Form::factory()->create();
    $grants->grant($user, Ability::FormsDeploy, Access::Change, $form->owner);

    gate()->authorize(Actor::user($user), Ability::FormsDeploy, Access::Change, $form);

    $request = $grants->requests[0];

    expect($request->ability)->toBe(Ability::FormsDeploy)
        ->and($request->access)->toBe(Access::Change)
        ->and($request->owner->is($form->owner))->toBeTrue()
        ->and($request->subject)->toBe($form)
        ->and($request->isOwnerContent())->toBeTrue();
});

it('asks at platform scope for a shared row and when nothing is named', function () {
    $grants = GrantTable::install();
    $user = platformUser();
    $grants->grant($user, Ability::TemplatesManage, Access::Change);
    $template = Template::factory()->shared()->create();

    expect(gate()->allows(Actor::user($user), Ability::TemplatesManage, Access::Change, $template))->toBeTrue()
        ->and(gate()->allows(Actor::user($user), Ability::TemplatesManage, Access::Change))->toBeTrue()
        ->and($grants->requests[0]->owner)->toBeNull()
        ->and($grants->requests[0]->isOwnerContent())->toBeFalse();
});

it('does not reuse a platform grant for an owner\'s content', function (Access $access) {
    $grants = GrantTable::install();
    $admin = platformUser();
    $grants->grant($admin, null, [Access::View, Access::Change]);
    $form = Form::factory()->create();
    $privateTemplate = Template::factory()->ownedBy($form->owner)->create();

    expect(gate()->allows(Actor::user($admin), Ability::TemplatesManage, $access))->toBeTrue()
        ->and(gate()->allows(Actor::user($admin), Ability::TemplatesManage, $access, $privateTemplate))->toBeFalse()
        ->and(gate()->allows(Actor::user($admin), Ability::FormsDeploy, $access, $form))->toBeFalse()
        ->and(gate()->allows(Actor::user($admin), Ability::FormsDeploy, $access, owner: $form->owner))->toBeFalse()
        ->and(collect($grants->requests)->map(fn ($request) => $request->owner?->getKey())->all())
        ->toBe([null, $form->owner_id, $form->owner_id, $form->owner_id]);
})->with(Access::cases());

it('does not reuse one owner\'s grant for another owner', function () {
    $grants = GrantTable::install();
    $member = platformUser();
    $ownForm = Form::factory()->create();
    $otherForm = Form::factory()->create();
    $grants->grant($member, null, [Access::View, Access::Change], $ownForm->owner);

    expect(gate()->allows(Actor::user($member), Ability::FormsDeploy, Access::View, $ownForm))->toBeTrue()
        ->and(gate()->allows(Actor::user($member), Ability::FormsDeploy, Access::View, $otherForm))->toBeFalse()
        ->and(gate()->allows(Actor::user($member), Ability::FormsDeploy, Access::View))->toBeFalse();
});

it('throws on a forged owner, even for a user granted everything for that owner', function (Access $access) {
    $grants = GrantTable::install();
    $attacker = platformUser();
    $victimForm = Form::factory()->create();
    $attackersTeam = Team::factory()->create();
    $grants->grant($attacker, null, [Access::View, Access::Change], $attackersTeam);
    $grants->grant($attacker, null, [Access::View, Access::Change]);

    expect(fn () => gate()->authorize(Actor::user($attacker), Ability::FormsDeploy, $access, $victimForm, $attackersTeam))->toThrow(OwnerMismatch::class)
        ->and(fn () => gate()->allows(Actor::user($attacker), Ability::FormsDeploy, $access, $victimForm, $attackersTeam))->toThrow(OwnerMismatch::class)
        ->and(fn () => gate()->authorize(Actor::system('forged'), Ability::FormsDeploy, $access, $victimForm, $attackersTeam))->toThrow(OwnerMismatch::class)
        ->and($grants->requests)->toBe([]);
})->with(Access::cases());

it('accepts the true owner named beside the row', function () {
    $grants = GrantTable::install();
    $user = platformUser();
    $form = Form::factory()->create();
    $grants->grant($user, Ability::FormsDeploy, Access::Change, $form->owner);

    expect(gate()->allows(Actor::user($user), Ability::FormsDeploy, Access::Change, $form, $form->owner))->toBeTrue();
});

it('asks about the named owner when their content on a shared row is touched', function () {
    $grants = GrantTable::install();
    $member = platformUser();
    $team = Team::factory()->create();
    $otherTeam = Team::factory()->create();
    $sharedList = ChoiceList::factory()->create(['template_id' => Template::factory()->shared()]);
    $grants->grant($member, Ability::OwnerChoicesManage, Access::Change, $team);

    expect(gate()->allows(Actor::user($member), Ability::OwnerChoicesManage, Access::Change, $sharedList, $team))->toBeTrue()
        ->and(gate()->allows(Actor::user($member), Ability::OwnerChoicesManage, Access::Change, $sharedList, $otherTeam))->toBeFalse()
        ->and(gate()->allows(Actor::user($member), Ability::OwnerChoicesManage, Access::Change, $sharedList))->toBeFalse();
});

it('refuses a change to an inactive owner and still allows a view', function () {
    $grants = GrantTable::install();
    $user = platformUser();
    $form = Form::factory()->create(['owner_id' => Team::factory()->inactive()]);
    $grants->grant($user, null, [Access::View, Access::Change], $form->owner);

    expect(gate()->allows(Actor::user($user), Ability::FormsDeploy, Access::View, $form))->toBeTrue()
        ->and(gate()->allows(Actor::user($user), Ability::FormsDeploy, Access::Change, $form))->toBeFalse()
        ->and(gate()->allows(Actor::user($user), Ability::FormsDeploy, Access::Change, owner: $form->owner))->toBeFalse();

    expect(fn () => gate()->authorize(Actor::user($user), Ability::FormsDeploy, Access::Change, $form))
        ->toThrow(OwnerInactive::class, "{$form->owner->name} is no longer active");
});

it('refuses a change to an inactive owner by the system actor too', function () {
    $form = Form::factory()->create(['owner_id' => Team::factory()->inactive()]);

    expect(fn () => gate()->authorize(Actor::system('scheduled deploy'), Ability::FormsDeploy, Access::Change, $form))->toThrow(OwnerInactive::class)
        ->and(gate()->allows(Actor::system('final pull'), Ability::SubmissionsView, Access::View, $form))->toBeTrue();
});

it('treats the owner model itself as its own owner', function () {
    $grants = GrantTable::install();
    $user = platformUser();
    $team = Team::factory()->create();
    $otherTeam = Team::factory()->create();
    $grants->grant($user, Ability::TemplatesPublish, Access::Change, $team);

    expect(gate()->allows(Actor::user($user), Ability::TemplatesPublish, Access::Change, $team))->toBeTrue()
        ->and(gate()->allows(Actor::user($user), Ability::TemplatesPublish, Access::Change, $otherTeam))->toBeFalse();

    expect(fn () => gate()->allows(Actor::user($user), Ability::TemplatesPublish, Access::Change, $otherTeam, $team))->toThrow(OwnerMismatch::class);
});

it('refuses a subject it cannot derive an owner from instead of treating it as shared', function () {
    $grants = GrantTable::install();
    $admin = platformUser();
    $grants->grant($admin, null, [Access::View, Access::Change]);
    $hostRow = Note::create(['notable_type' => 'team', 'notable_id' => 1, 'body' => 'Host row']);

    expect(fn () => gate()->allows(Actor::user($admin), Ability::TemplatesManage, Access::View, $hostRow))->toThrow(InvalidArgumentException::class)
        ->and(fn () => gate()->allows(Actor::user($admin), Ability::TemplatesManage, Access::View, $admin))->toThrow(InvalidArgumentException::class);
});

it('refuses a claimed owner that is not the configured owner model', function () {
    expect(fn () => gate()->allows(Actor::system('test'), Ability::FormsDeploy, Access::View, owner: new OtherOwnerModel))
        ->toThrow(InvalidArgumentException::class, 'models.form_owner');
});

it('maps each operation type to the ability that starts, retries and views it', function (OperationType $type, Ability $ability) {
    expect($type->ability())->toBe($ability);
})->with([
    [OperationType::TemplateImport, Ability::TemplatesManage],
    [OperationType::Deploy, Ability::FormsDeploy],
    [OperationType::Publish, Ability::FormsPublish],
    [OperationType::TranslationImport, Ability::TextsManage],
    [OperationType::Pull, Ability::SubmissionsView],
    [OperationType::EntityListSync, Ability::EntityListsManage],
    [OperationType::Archive, Ability::TemplatesPublish],
]);

class OtherOwnerModel extends Model implements FormOwner
{
    public function isActiveOwner(): bool
    {
        return true;
    }

    public function receivesTemplate(Template $template): bool
    {
        return true;
    }

    public function ownerName(): string
    {
        return 'Other owner model';
    }
}
