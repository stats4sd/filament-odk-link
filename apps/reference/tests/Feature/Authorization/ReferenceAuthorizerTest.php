<?php

use App\Models\Team;
use App\Models\User;
use App\OdkLink\ReferenceAuthorizer;
use Database\Seeders\ReferenceUsersSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Contracts\OdkLinkAuthorizer;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Template;

/*
 * D27–28 / L82: the host's authoriser on the seeded profiles. A platform admin sees every team's content
 * and changes none of it until the host gives the named edit grant.
 */

function teamNamed(string $name): Team
{
    return Team::query()->where('name', $name)->sole();
}

function allowed(User $user, Ability $ability, Access $access, ?Form $form = null): bool
{
    return app(AccessGate::class)->allows(Actor::user($user), $ability, $access, $form);
}

/** A role holding only the named edit grant, the way a host would hand it out. */
function giveEditGrant(User $user): void
{
    $user->assignRole(Role::findOrCreate('Team Content Editor', 'web')->givePermissionTo(RolesAndPermissionsSeeder::EditTeamContent));
}

it('is the authoriser this app binds', function () {
    expect(app(OdkLinkAuthorizer::class))->toBeInstanceOf(ReferenceAuthorizer::class);
});

it('answers each seeded profile for its own team, another team and the platform', function (string $email, string $ownTeam, string $otherTeam, array $expected, Ability $ability) {
    $user = seededUser($email);
    $ownForm = Form::factory()->ownedBy(teamNamed($ownTeam))->create();
    $otherForm = Form::factory()->ownedBy(teamNamed($otherTeam))->create();

    expect([
        'own team' => [allowed($user, $ability, Access::View, $ownForm), allowed($user, $ability, Access::Change, $ownForm)],
        'other team' => [allowed($user, $ability, Access::View, $otherForm), allowed($user, $ability, Access::Change, $otherForm)],
        'platform' => [allowed($user, $ability, Access::View), allowed($user, $ability, Access::Change)],
    ])->toBe($expected);
})->with([
    'platform admin: sees every team, changes only platform content' => [
        ReferenceUsersSeeder::PlatformAdminEmail, ReferenceUsersSeeder::ReferenceTeam, ReferenceUsersSeeder::SecondTeam,
        ['own team' => [true, false], 'other team' => [true, false], 'platform' => [true, true]],
    ],
    'panel admin: sees everything, changes nothing' => [
        ReferenceUsersSeeder::PanelAdminEmail, ReferenceUsersSeeder::SecondTeam, ReferenceUsersSeeder::ReferenceTeam,
        ['own team' => [true, false], 'other team' => [true, false], 'platform' => [true, false]],
    ],
    'team manager: views and changes the own team only' => [
        ReferenceUsersSeeder::TeamManagerEmail, ReferenceUsersSeeder::ReferenceTeam, ReferenceUsersSeeder::SecondTeam,
        ['own team' => [true, true], 'other team' => [false, false], 'platform' => [false, false]],
    ],
    'team member: views the own team only' => [
        ReferenceUsersSeeder::TeamMemberEmail, ReferenceUsersSeeder::ReferenceTeam, ReferenceUsersSeeder::SecondTeam,
        ['own team' => [true, false], 'other team' => [false, false], 'platform' => [false, false]],
    ],
])->with(Ability::cases());

it('gives a user with no role and no team nothing', function (Ability $ability, Access $access) {
    seededAdmin();
    $nobody = User::factory()->create();
    $form = Form::factory()->ownedBy(teamNamed(ReferenceUsersSeeder::ReferenceTeam))->create();

    expect(allowed($nobody, $ability, $access, $form))->toBeFalse()
        ->and(allowed($nobody, $ability, $access))->toBeFalse();
})->with(Ability::cases())->with(Access::cases());

it('gives a member of a team with no permission nothing, and a permission holder outside the team nothing', function () {
    seededAdmin();
    $referenceTeam = teamNamed(ReferenceUsersSeeder::ReferenceTeam);
    $form = Form::factory()->ownedBy($referenceTeam)->create();
    $memberWithoutRole = User::factory()->create();
    $memberWithoutRole->teams()->attach($referenceTeam);
    $managerElsewhere = User::factory()->create();
    $managerElsewhere->assignRole(RolesAndPermissionsSeeder::TeamManager);
    $managerElsewhere->teams()->attach(teamNamed(ReferenceUsersSeeder::SecondTeam));

    expect(allowed($memberWithoutRole, Ability::FormsDeploy, Access::View, $form))->toBeFalse()
        ->and(allowed($managerElsewhere, Ability::FormsDeploy, Access::View, $form))->toBeFalse()
        ->and(allowed($managerElsewhere, Ability::FormsDeploy, Access::Change, $form))->toBeFalse();
});

it('lets an admin change a team\'s content only with the named edit grant', function (string $email) {
    $admin = seededUser($email);
    $form = Form::factory()->ownedBy(teamNamed(ReferenceUsersSeeder::ReferenceTeam))->create();
    $secondTeamForm = Form::factory()->ownedBy(teamNamed(ReferenceUsersSeeder::SecondTeam))->create();

    expect(allowed($admin, Ability::FormsDeploy, Access::Change, $form))->toBeFalse()
        ->and(allowed($admin, Ability::FormsDeploy, Access::Change, $secondTeamForm))->toBeFalse();

    giveEditGrant($admin);

    expect(allowed($admin->fresh(), Ability::FormsDeploy, Access::Change, $form))->toBeTrue()
        ->and(allowed($admin->fresh(), Ability::FormsDeploy, Access::Change, $secondTeamForm))->toBeTrue()
        ->and(allowed($admin->fresh(), Ability::SubmissionsView, Access::View, $form))->toBeTrue();
})->with([
    'platform admin' => [ReferenceUsersSeeder::PlatformAdminEmail],
    'panel admin' => [ReferenceUsersSeeder::PanelAdminEmail],
]);

it('seeds the edit grant as a permission that no role holds', function () {
    seededAdmin();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $grant = Permission::findByName(RolesAndPermissionsSeeder::EditTeamContent, 'web');

    expect($grant->roles()->count())->toBe(0)
        ->and(User::permission(RolesAndPermissionsSeeder::EditTeamContent)->count())->toBe(0);
});

it('does not let the edit grant reach platform content', function () {
    $panelAdmin = seededUser(ReferenceUsersSeeder::PanelAdminEmail);
    giveEditGrant($panelAdmin);
    $sharedTemplate = Template::factory()->shared()->create();

    expect(app(AccessGate::class)->allows(Actor::user($panelAdmin->fresh()), Ability::TemplatesManage, Access::Change, $sharedTemplate))->toBeFalse()
        ->and(app(AccessGate::class)->allows(Actor::user($panelAdmin->fresh()), Ability::TemplatesManage, Access::View, $sharedTemplate))->toBeTrue();
});

it('treats a private template\'s content as its team\'s, not as platform content', function () {
    $platformAdmin = seededAdmin();
    $manager = seededUser(ReferenceUsersSeeder::TeamManagerEmail);
    $privateTemplate = Template::factory()->ownedBy(teamNamed(ReferenceUsersSeeder::SecondTeam))->create();

    expect(app(AccessGate::class)->allows(Actor::user($platformAdmin), Ability::TemplatesManage, Access::Change, $privateTemplate))->toBeFalse()
        ->and(app(AccessGate::class)->allows(Actor::user($manager), Ability::TemplatesManage, Access::View, $privateTemplate))->toBeFalse();
});

it('refuses the manager who names their own team for another team\'s form', function () {
    $manager = seededUser(ReferenceUsersSeeder::TeamManagerEmail);
    $secondTeamForm = Form::factory()->ownedBy(teamNamed(ReferenceUsersSeeder::SecondTeam))->create();

    expect(fn () => app(AccessGate::class)->authorize(Actor::user($manager), Ability::FormsDeploy, Access::Change, $secondTeamForm, teamNamed(ReferenceUsersSeeder::ReferenceTeam)))
        ->toThrow(OwnerMismatch::class);
});
