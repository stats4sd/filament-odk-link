<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\AppUserProvisioner;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\AppUserRefused;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Exceptions\ProvisioningRefused;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\Form;

/**
 * Makes an app user for one enumerator of an owner, limited to the forms named. With no form it can list,
 * download and submit nothing until `SetAppUserForms` names some.
 *
 * The display name is what ODK Central records as the submitter. It is unique among the live app users of
 * the owner's project, which is also what lets a call that failed part-way be made again: the same name
 * resumes the unfinished app user and never makes a second one.
 */
class CreateEnumeratorAppUser
{
    public const int DisplayNameLength = 255;

    public function __construct(
        private AccessGate $gate,
        private AppUserProvisioner $provisioner,
    ) {}

    /**
     * @param  array<Form>  $forms  Forms of this owner.
     *
     * @throws AccessDenied
     * @throws OwnerMismatch a form is not the owner's
     * @throws OwnerInactive
     * @throws AppUserRefused `display_name_invalid` or `display_name_taken`
     * @throws MissingPrecondition ODK Central is not configured
     * @throws ProvisioningRefused
     * @throws CentralRequestFailed
     */
    public function handle(Actor $by, Model & FormOwner $owner, string $displayName, array $forms = []): AppUser
    {
        $this->gate->authorize($by, Ability::AppUsersManage, Access::Change, owner: $owner);

        $forms = $this->formsOf($owner, $forms);
        $displayName = trim($displayName);

        if ($displayName === '' || mb_strlen($displayName) > self::DisplayNameLength) {
            throw AppUserRefused::because(AppUserRefused::DisplayNameInvalid);
        }

        return $this->provisioner->enumerator($owner, $displayName, $forms);
    }

    /**
     * The forms as the database has them now, never as the caller handed them in.
     *
     * @param  array<Form>  $forms
     * @return Collection<int, Form>
     *
     * @throws OwnerMismatch
     */
    private function formsOf(Model & FormOwner $owner, array $forms): Collection
    {
        $ids = array_values(array_unique(array_map(fn (Form $form): int => (int) $form->getKey(), $forms)));
        $found = Form::query()->whereKey($ids)->where('owner_id', $owner->getKey())->orderBy('id')->get();

        if ($found->count() !== count($ids)) {
            throw OwnerMismatch::forgedOwner();
        }

        return $found;
    }
}
