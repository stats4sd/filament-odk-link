<?php

namespace App\OdkLink;

use App\Models\User;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessRequest;
use Stats4sd\OdkLink\Core\Contracts\OdkLinkAuthorizer;
use Stats4sd\OdkLink\Core\Contracts\PlatformUser;

/**
 * The read-only admin pattern (D27–28), on this app's Spatie permissions.
 *
 * The answer depends on the scope and the access, not on which of the nine abilities is asked: this app
 * has one permission for viewing a team's ODK content and one for changing it. A host that needs finer
 * control maps `$request->ability` to its own permissions here.
 *
 * | Scope                  | View                                             | Change                                |
 * | Platform (no owner)    | `access admin panel`                             | `manage platform forms`               |
 * | A team's content       | `access admin panel`, or a member of that team   | a member of that team with            |
 * |                        | with `view team forms` or `manage team forms`,   | `manage team forms`, or the named     |
 * |                        | or the named grant `edit team content`           | grant `edit team content`             |
 *
 * An admin therefore sees every team's content and changes none of it, including the content of a team
 * they belong to, until the host gives them `edit team content`. No role name is checked.
 */
class ReferenceAuthorizer implements OdkLinkAuthorizer
{
    public const string ManagePlatformForms = 'manage platform forms';

    public const string ManageTeamForms = 'manage team forms';

    public const string ViewTeamForms = 'view team forms';

    public const string EditTeamContent = 'edit team content';

    public function allows(?PlatformUser $actor, AccessRequest $request): bool
    {
        if (! $actor instanceof User) {
            return false;
        }

        if (! $request->isOwnerContent()) {
            return $actor->can($request->access === Access::View ? User::AccessAdminPanel : self::ManagePlatformForms);
        }

        if ($actor->can(self::EditTeamContent)) {
            return true;
        }

        $isMember = $actor->teams()->whereKey($request->owner->getKey())->exists();

        if ($request->access === Access::Change) {
            return $isMember && $actor->can(self::ManageTeamForms);
        }

        return $actor->can(User::AccessAdminPanel)
            || ($isMember && $actor->canAny([self::ViewTeamForms, self::ManageTeamForms]));
    }
}
