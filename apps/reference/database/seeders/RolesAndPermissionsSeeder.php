<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Host-owned roles and permissions. Four roles give the four permission profiles
 * the reference users are seeded with (see ReferenceUsersSeeder).
 *
 * `Super Admin` is the role ReferenceRoleResolver selects notification recipients by.
 * The `roles.xlsform-admin` role and the team permissions are not checked by any package
 * code: they exist so the Part C authoriser (C2b) has host abilities to map to.
 */
class RolesAndPermissionsSeeder extends Seeder
{
    public const string SuperAdmin = 'Super Admin';

    public const string PanelAdmin = 'Panel Admin';

    public const string TeamManager = 'Team Manager';

    public const string TeamMember = 'Team Member';

    public const string ManageTeamForms = 'manage team forms';

    public const string ViewTeamForms = 'view team forms';

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([User::AccessAdminPanel, self::ManageTeamForms, self::ViewTeamForms] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        Role::findOrCreate(self::SuperAdmin, 'web')
            ->syncPermissions([User::AccessAdminPanel]);

        Role::findOrCreate(config('odk-link.roles.xlsform-admin'), 'web');

        Role::findOrCreate(self::PanelAdmin, 'web')
            ->syncPermissions([User::AccessAdminPanel]);

        Role::findOrCreate(self::TeamManager, 'web')
            ->syncPermissions([self::ManageTeamForms, self::ViewTeamForms]);

        Role::findOrCreate(self::TeamMember, 'web')
            ->syncPermissions([self::ViewTeamForms]);
    }
}
