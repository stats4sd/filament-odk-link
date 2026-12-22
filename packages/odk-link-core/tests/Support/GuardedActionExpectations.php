<?php

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;

/**
 * The protections every guarded action must show (L82). Each action added from C3 on calls this once.
 *
 * `$call` receives the actor and, when it declares a second parameter, the owner the caller claims (null
 * when none is claimed). It must perform the action on `$subject` and succeed for a granted actor.
 *
 * The call is run:
 *
 * 1. as a user with no grant: AccessDenied;
 * 2. as a user granted the same ability for another owner: AccessDenied;
 * 3. as that user, naming their own owner for the subject (a forged owner): OwnerMismatch when the call
 *    accepts an owner, else AccessDenied;
 * 4. as a granted user while the owner is inactive: OwnerInactive for a change, success for a view;
 * 5. as a granted user of an active owner: success, so the four refusals above cannot pass vacuously.
 *
 * Cases 3 and 4 need an owner and are left out for a shared subject.
 */
function expectGuarded(Closure $call, Ability $ability, Model $subject, Access $access = Access::Change): void
{
    $grants = GrantTable::install();
    $acceptsOwner = (new ReflectionFunction($call))->getNumberOfParameters() >= 2;
    $run = fn (User $user, ?Team $claimedOwner = null) => fn () => $acceptsOwner ? $call(Actor::user($user), $claimedOwner) : $call(Actor::user($user));

    $ownerId = $subject instanceof Owned ? $subject->ownerId() : null;
    $owner = $ownerId === null ? null : Team::query()->findOrFail($ownerId);
    $otherOwner = Team::factory()->create();

    $ungranted = User::create(['name' => 'Ungranted user']);
    $otherTeamUser = User::create(['name' => 'Other team user']);
    $granted = User::create(['name' => 'Granted user']);
    $grants->grant($otherTeamUser, $ability, [Access::View, Access::Change], $otherOwner);
    $grants->grant($granted, $ability, [Access::View, Access::Change], $owner);

    expect($run($ungranted))->toThrow(AccessDenied::class);
    expect($run($otherTeamUser))->toThrow(AccessDenied::class);

    if ($owner !== null) {
        expect($run($otherTeamUser, $otherOwner))->toThrow($acceptsOwner ? OwnerMismatch::class : AccessDenied::class);

        $owner->forceFill(['archived_at' => now()])->save();

        if ($access === Access::Change) {
            expect($run($granted))->toThrow(OwnerInactive::class);
        } else {
            $run($granted)();
        }

        $owner->forceFill(['archived_at' => null])->save();
    }

    $run($granted)();
}
