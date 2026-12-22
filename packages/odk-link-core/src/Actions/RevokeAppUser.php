<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\AppUserProvisioner;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Exceptions\ProvisioningRefused;
use Stats4sd\OdkLink\Core\Models\AppUser;

/**
 * Ends an app user's access for good. ODK Central deletes the app user first, which refuses its token at
 * once; only then is the row stamped, its token cleared and its forms removed. If the second half fails the
 * app user still shows as live here while ODK Central already refuses it, and the same call again finishes.
 *
 * Revoking an app user that is already revoked sends nothing and writes nothing. A revoked shared app user is
 * replaced by the next `EnsureAppUser`.
 */
class RevokeAppUser
{
    public function __construct(
        private AccessGate $gate,
        private AppUserProvisioner $provisioner,
    ) {}

    /**
     * @throws AccessDenied
     * @throws OwnerMismatch the app user is gone
     * @throws OwnerInactive
     * @throws MissingPrecondition ODK Central is not configured
     * @throws ProvisioningRefused `provisioning_busy`
     * @throws CentralRequestFailed
     */
    public function handle(Actor $by, AppUser $appUser): AppUser
    {
        $appUser = AppUser::query()->find($appUser->getKey()) ?? throw OwnerMismatch::forgedOwner();

        $this->gate->authorize($by, Ability::AppUsersManage, Access::Change, $appUser);

        return $this->provisioner->revoke($appUser);
    }
}
