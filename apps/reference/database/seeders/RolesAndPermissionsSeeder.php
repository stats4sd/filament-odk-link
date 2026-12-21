<?php

namespace Database\Seeders;

use App\Models\User;
use App\OdkLink\ReferenceAuthorizer;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Host-owned roles and permissions. Four roles give the four permission profiles
 * the reference users are seeded with (see ReferenceUsersSeeder).
 *
 * `Super Admin` is the role ReferenceAdministrators selects notification recipients by.
 * ReferenceAuthorizer maps the package's abilities to the permissions below; it checks no role.
 * `edit team content` is the named grant that lets an admin change a team's content: no seeded
 * role holds it, so the host has to give it out on purpose. The `roles.xlsform-admin` role is
 * not checked by anything.
 */
class RolesAndPermissionsSeeder extends Seeder
{
    public const string SuperAdmin = 'Super Admin';

    public const string PanelAdmin = 'Panel Admin';

    public const string TeamManager = 'Team Manager';

    public const string TeamMember = 'Team Member';

    public const string ManagePlatformForms = ReferenceAuthorizer::ManagePlatformForms;

    public const string ManageTeamForms = ReferenceAuthorizer::ManageTeamForms;

    public const string ViewTeamForms = ReferenceAuthorizer::ViewTeamForms;

    public const string EditTeamContent = ReferenceAuthorizer::EditTeamContent;

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([User::AccessAdminPanel, self::ManagePlatformForms, self::ManageTeamForms, self::ViewTeamForms, self::EditTeamContent] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        Role::findOrCreate(self::SuperAdmin, 'web')
            ->syncPermissions([User::AccessAdminPanel, self::ManagePlatformForms]);

        Role::findOrCreate(config('odk-link.roles.xlsform-admin'), 'web');

        Role::findOrCreate(self::PanelAdmin, 'web')
            ->syncPermissions([User::AccessAdminPanel]);

        Role::findOrCreate(self::TeamManager, 'web')
            ->syncPermissions([self::ManageTeamForms, self::ViewTeamForms]);

        Role::findOrCreate(self::TeamMember, 'web')
            ->syncPermissions([self::ViewTeamForms]);
    }
}
