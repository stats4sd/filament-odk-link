<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\CentralConnection;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OperationDispatchFailed;
use Stats4sd\OdkLink\Core\Exceptions\OwnerArchiving;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Forms\Build\DraftBatch;
use Stats4sd\OdkLink\Core\Forms\Build\DraftBatchResult;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;

/**
 * Queues a deploy for each of an owner's forms whose draft is missing or out of date: one operation per
 * form, as `DeployDraft` starts it. Nothing is resolved or sent in the request.
 *
 * The ability is `forms.deploy` with change access at the owner's scope; each form is then authorised again
 * by its own start. A form that is already being deployed or published is reported and the rest go on.
 */
class DeployOwnerDrafts
{
    public function __construct(
        private AccessGate $gate,
        private ConfiguredModels $models,
        private DraftBatch $batch,
    ) {}

    /**
     * @param  bool  $onlyChanged  False also starts a deploy for a form whose draft is current.
     *
     * @throws AccessDenied|OwnerInactive|OwnerArchiving
     * @throws MissingPrecondition ODK Central is not configured; nothing is started
     * @throws OperationDispatchFailed one run could not be queued; the forms before it are queued
     */
    public function handle(Actor $by, Model & FormOwner $owner, bool $onlyChanged = true): DraftBatchResult
    {
        $this->models->validateOwner($owner);
        $this->models->validateUser($by->platformUser());
        $this->gate->authorize($by, Ability::FormsDeploy, Access::Change, owner: $owner);
        CentralConnection::required();

        return $this->batch->start($by, Form::query()->where('owner_id', $owner->getKey()), $onlyChanged, reportDenied: false);
    }
}
