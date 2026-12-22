<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\ProjectProvisioner;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\ProvisioningRefused;
use Stats4sd\OdkLink\Core\Models\Project;

/**
 * Gives an owner its project on ODK Central, or the platform its own project when no owner is named. The
 * project is created the first time it is asked for and found again every time after: asking twice, or again
 * after a failure, never makes a second one.
 *
 * It runs inside the request and starts no operation. The ability is `forms.deploy` at the owner's scope, or
 * `templates.manage` at platform scope for the platform's project, where templates are checked.
 */
class EnsureProject
{
    public function __construct(
        private AccessGate $gate,
        private ProjectProvisioner $provisioner,
    ) {}

    /**
     * @throws AccessDenied
     * @throws OwnerInactive
     * @throws MissingPrecondition ODK Central is not configured
     * @throws ProvisioningRefused the project is archived, gone from ODK Central, or being provisioned by another request
     * @throws CentralRequestFailed
     */
    public function handle(Actor $by, (Model & FormOwner) | null $owner = null): Project
    {
        if ($owner === null) {
            $this->gate->authorize($by, Ability::TemplatesManage, Access::Change);
        } else {
            $this->gate->authorize($by, Ability::FormsDeploy, Access::Change, owner: $owner);
        }

        return $this->provisioner->ensure($owner);
    }
}
