<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\CentralConnection;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\DeployRefused;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OperationAlreadyRunning;
use Stats4sd\OdkLink\Core\Exceptions\OperationDispatchFailed;
use Stats4sd\OdkLink\Core\Exceptions\OwnerArchiving;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Jobs\PublishFormJob;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Operations\Operations;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;

/**
 * Queues the publishing of a form on ODK Central: the job brings the draft up to date when it is not,
 * publishes it under its build's version, gives the form's app users access and makes a draft of the
 * published version again. Publishing a form that has not changed since it was published makes no new
 * version.
 *
 * The ability is `forms.publish` with change access on the form; `forms.deploy` is not needed, because
 * bringing the draft up to date is part of publishing. It shares the form's build lock with a deploy.
 */
class PublishForm
{
    public function __construct(
        private Operations $operations,
        private ConfiguredModels $models,
    ) {}

    /**
     * Returns the queued operation.
     *
     * @throws AccessDenied|OwnerInactive|OwnerArchiving
     * @throws MissingPrecondition ODK Central is not configured; nothing is started
     * @throws DeployRefused `form_closed`; nothing is started
     * @throws OperationAlreadyRunning a deploy or a publish of this form is queued or running
     * @throws OperationDispatchFailed the run is recorded as failed
     */
    public function handle(Actor $by, Form $form): Operation
    {
        $this->models->validateUser($by->platformUser());
        CentralConnection::required();

        return $this->operations->start(
            OperationType::Publish,
            $form,
            $by,
            job: fn (Operation $operation) => PublishFormJob::for($operation),
            within: fn () => DeployDraft::refuseClosed($form),
        );
    }
}
