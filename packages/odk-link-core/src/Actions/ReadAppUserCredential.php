<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\AppUserCredential;
use Stats4sd\OdkLink\Core\Central\CentralConnection;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\AppUserRefused;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Models\AppUser;

/**
 * Reads what a device needs to collect data as an app user: the server address that carries its token, and
 * the settings ODK Collect takes from a QR code. This is the only way a token leaves the model.
 *
 * It asks nothing of ODK Central. Viewing an owner's access is enough: an administrator who may only look can
 * hand a device its credential and change nothing.
 */
class ReadAppUserCredential
{
    public function __construct(private AccessGate $gate) {}

    /**
     * @throws AccessDenied
     * @throws OwnerMismatch the app user is gone
     * @throws AppUserRefused `not_available` for an app user that is revoked or not yet set up on ODK Central
     * @throws MissingPrecondition ODK Central is not configured
     */
    public function handle(Actor $by, AppUser $appUser): AppUserCredential
    {
        $appUser = AppUser::query()->with('project')->find($appUser->getKey()) ?? throw OwnerMismatch::forgedOwner();

        $this->gate->authorize($by, Ability::AppUsersManage, Access::View, $appUser);

        $project = $appUser->project;
        $token = $appUser->revoked_at === null ? $appUser->token : null;

        if ($token === null || $appUser->central_id === null || $project?->central_project_id === null) {
            throw AppUserRefused::because(AppUserRefused::NotAvailable);
        }

        return new AppUserCredential(
            CentralConnection::required()->url,
            $token,
            (int) $project->central_project_id,
            $project->name,
            $appUser->display_name,
        );
    }
}
