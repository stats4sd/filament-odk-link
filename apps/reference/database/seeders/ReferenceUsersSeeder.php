<?php

namespace Database\Seeders;

use App\Models\Team;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Two teams and four users, one per permission profile. Every password is `password`.
 *
 * | User                    | Roles                 | Teams          |
 * | admin@example.com       | Super Admin, admin    | Reference Team |
 * | panel-admin@example.com | Panel Admin           | Second Team    |
 * | manager@example.com     | Team Manager          | Reference Team |
 * | member@example.com      | Team Member           | Reference Team |
 *
 * For an action on the Reference Team this gives an allowed actor (manager), a denied
 * actor (member) and another team's user (panel admin). The panel admin is also the
 * host-authorised admin-panel user who holds neither package-facing role.
 *
 * Creating a Team calls ODK Central when `ODK_URL` is set (the package's `created` hook).
 */
class ReferenceUsersSeeder extends Seeder
{
    public const string ReferenceTeam = 'Reference Team';

    public const string SecondTeam = 'Second Team';

    public const string PlatformAdminEmail = 'admin@example.com';

    public const string PanelAdminEmail = 'panel-admin@example.com';

    public const string TeamManagerEmail = 'manager@example.com';

    public const string TeamMemberEmail = 'member@example.com';

    public function run(): void
    {
        $this->call(RolesAndPermissionsSeeder::class);

        $referenceTeam = Team::query()->firstOrCreate(['name' => self::ReferenceTeam]);
        $secondTeam = Team::query()->firstOrCreate(['name' => self::SecondTeam]);

        $this->seedUser(
            self::PlatformAdminEmail,
            'Reference Admin',
            [RolesAndPermissionsSeeder::SuperAdmin, config('odk-link.roles.xlsform-admin')],
            $referenceTeam,
        );
        $this->seedUser(self::PanelAdminEmail, 'Panel Admin', [RolesAndPermissionsSeeder::PanelAdmin], $secondTeam);
        $this->seedUser(self::TeamManagerEmail, 'Team Manager', [RolesAndPermissionsSeeder::TeamManager], $referenceTeam);
        $this->seedUser(self::TeamMemberEmail, 'Team Member', [RolesAndPermissionsSeeder::TeamMember], $referenceTeam);
    }

    /**
     * @param  array<int, string>  $roles
     */
    private function seedUser(string $email, string $name, array $roles, Team $team): void
    {
        $user = User::query()->firstOrCreate(
            ['email' => $email],
            ['name' => $name, 'password' => 'password'],
        );

        $user->syncRoles($roles);
        $user->teams()->syncWithoutDetaching([$team->id]);
    }
}
