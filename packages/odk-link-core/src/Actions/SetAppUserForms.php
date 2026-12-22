<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\FormAccess;
use Stats4sd\OdkLink\Core\Enums\AppUserScope;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\AppUserRefused;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Exceptions\ProvisioningRefused;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Support\ProvisioningLock;

/**
 * Sets the forms an enumerator's app user reaches to exactly the list given.
 *
 * A form taken away is unassigned on ODK Central before its row is deleted, so a failure never leaves access
 * the platform no longer shows. A form added gets its row first and is then assigned when it is published;
 * until then the row is the recorded intent. The same list again sends nothing and writes nothing.
 */
class SetAppUserForms
{
    public function __construct(
        private AccessGate $gate,
        private FormAccess $access,
        private ProvisioningLock $lock,
    ) {}

    /**
     * @param  array<Form>  $forms  Forms of the app user's owner.
     *
     * @throws AccessDenied
     * @throws OwnerMismatch the app user is gone, or a form is not its owner's
     * @throws OwnerInactive
     * @throws AppUserRefused `shared_has_every_form` or `revoked`
     * @throws MissingPrecondition ODK Central is not configured
     * @throws ProvisioningRefused `provisioning_busy`
     * @throws CentralRequestFailed
     */
    public function handle(Actor $by, AppUser $appUser, array $forms): AppUser
    {
        $appUser = AppUser::query()->find($appUser->getKey()) ?? throw OwnerMismatch::forgedOwner();

        $this->gate->authorize($by, Ability::AppUsersManage, Access::Change, $appUser);

        if ($appUser->scope === AppUserScope::Owner) {
            throw AppUserRefused::because(AppUserRefused::SharedHasEveryForm);
        }

        if ($appUser->revoked_at !== null) {
            throw AppUserRefused::because(AppUserRefused::Revoked);
        }

        $ownerId = (int) $appUser->ownerId();
        $wanted = array_values(array_unique(array_map(fn (Form $form): int => (int) $form->getKey(), $forms)));

        if (Form::query()->whereKey($wanted)->where('owner_id', $ownerId)->count() !== count($wanted)) {
            throw OwnerMismatch::forgedOwner();
        }

        $this->lock->hold($ownerId, function () use ($appUser, $wanted): void {
            $current = $appUser->forms()->pluck('odk_forms.id')->map(fn (mixed $id): int => (int) $id)->all();

            foreach (Form::query()->whereKey(array_diff($current, $wanted))->orderBy('id')->get() as $removed) {
                $this->access->withdraw($appUser, $removed);
            }

            foreach (Form::query()->whereKey(array_diff($wanted, $current))->orderBy('id')->get() as $added) {
                $appUser->forms()->attach($added->getKey());
                $this->access->sync($added);
            }
        });

        return $appUser;
    }
}
