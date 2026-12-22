<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\AppUserProvisioner;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\ProvisioningRefused;
use Stats4sd\OdkLink\Core\Models\AppUser;

/**
 * Gives an owner its shared app user: the one credential of its project that reaches every published form of
 * the owner. It is created the first time it is asked for, found again every time after, and replaced when it
 * was revoked on ODK Central by hand. The owner's project is made on the way when it has none.
 *
 * Only the shared credential can be "ensured": an enumerator's is made with `CreateEnumeratorAppUser`.
 * It runs inside the request and starts no operation.
 */
class EnsureAppUser
{
    public function __construct(
        private AccessGate $gate,
        private AppUserProvisioner $provisioner,
    ) {}

    /**
     * @throws AccessDenied
     * @throws OwnerInactive
     * @throws MissingPrecondition ODK Central is not configured
     * @throws ProvisioningRefused
     * @throws CentralRequestFailed
     */
    public function handle(Actor $by, Model & FormOwner $owner): AppUser
    {
        $this->gate->authorize($by, Ability::AppUsersManage, Access::Change, owner: $owner);

        return $this->provisioner->shared($owner);
    }
}
