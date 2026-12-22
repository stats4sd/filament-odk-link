<?php

use App\Models\Team;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\ReferenceUsersSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Contracts\AdministratorResolver;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\seed;

function seededTeam(string $name): Team
{
    return Team::query()->where('name', $name)->sole();
}

it('seeds two teams and four users, and seeding twice adds nothing', function () {
    seed(DatabaseSeeder::class);
    seed(DatabaseSeeder::class);

    expect(Team::query()->orderBy('id')->pluck('name')->all())
        ->toBe([ReferenceUsersSeeder::ReferenceTeam, ReferenceUsersSeeder::SecondTeam])
        ->and(User::query()->orderBy('id')->pluck('email')->all())
        ->toBe([
            ReferenceUsersSeeder::PlatformAdminEmail,
            ReferenceUsersSeeder::PanelAdminEmail,
            ReferenceUsersSeeder::TeamManagerEmail,
            ReferenceUsersSeeder::TeamMemberEmail,
        ]);
});

it('gives each seeded user a distinct permission profile', function (string $email, array $roles, bool $canManageForms, bool $canViewForms) {
    $user = seededUser($email);

    expect($user->getRoleNames()->sort()->values()->all())->toBe($roles)
        ->and($user->can(RolesAndPermissionsSeeder::ManageTeamForms))->toBe($canManageForms)
        ->and($user->can(RolesAndPermissionsSeeder::ViewTeamForms))->toBe($canViewForms);
})->with([
    'platform admin' => [ReferenceUsersSeeder::PlatformAdminEmail, ['Super Admin', 'admin'], false, false],
    'panel admin' => [ReferenceUsersSeeder::PanelAdminEmail, ['Panel Admin'], false, false],
    'team manager' => [ReferenceUsersSeeder::TeamManagerEmail, ['Team Manager'], true, true],
    'team member' => [ReferenceUsersSeeder::TeamMemberEmail, ['Team Member'], false, true],
]);

it('lets only users with the host permission into the admin panel', function (string $email, int $status) {
    actingAs(seededUser($email));

    get('/admin')->assertStatus($status);
})->with([
    'platform admin' => [ReferenceUsersSeeder::PlatformAdminEmail, 200],
    'panel admin without a package role' => [ReferenceUsersSeeder::PanelAdminEmail, 200],
    'team manager' => [ReferenceUsersSeeder::TeamManagerEmail, 403],
    'team member' => [ReferenceUsersSeeder::TeamMemberEmail, 403],
]);

it('opens a team dashboard to its own members and hides it from another team\'s user', function (string $email, string $ownTeam, string $otherTeam) {
    actingAs(seededUser($email));

    get('/team/'.seededTeam($ownTeam)->getKey())->assertOk();
    get('/team/'.seededTeam($otherTeam)->getKey())->assertNotFound();
})->with([
    'platform admin' => [ReferenceUsersSeeder::PlatformAdminEmail, ReferenceUsersSeeder::ReferenceTeam, ReferenceUsersSeeder::SecondTeam],
    'panel admin' => [ReferenceUsersSeeder::PanelAdminEmail, ReferenceUsersSeeder::SecondTeam, ReferenceUsersSeeder::ReferenceTeam],
    'team manager' => [ReferenceUsersSeeder::TeamManagerEmail, ReferenceUsersSeeder::ReferenceTeam, ReferenceUsersSeeder::SecondTeam],
    'team member' => [ReferenceUsersSeeder::TeamMemberEmail, ReferenceUsersSeeder::ReferenceTeam, ReferenceUsersSeeder::SecondTeam],
]);

it('sends operational notifications to the platform admin only', function () {
    seed(DatabaseSeeder::class);

    expect(app(AdministratorResolver::class)->administrators()->pluck('email')->all())
        ->toBe([ReferenceUsersSeeder::PlatformAdminEmail]);
});

it('refuses a team membership for a team that does not exist, because foreign keys are enforced', function () {
    $user = User::factory()->create();
    $missingTeamId = (int) Team::query()->max('id') + 1;

    expect(fn () => DB::table('team_user')->insert(['team_id' => $missingTeamId, 'user_id' => $user->id]))
        ->toThrow(QueryException::class, 'foreign key constraint');
});
