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
use Stats4sd\OdkLink\Core\Jobs\DeployDraftJob;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Operations\Operations;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;

/**
 * Queues the sending of a form to ODK Central as a draft. Nothing is resolved, validated or sent in the
 * request: the job builds the form and sends it, and `ValidateFormDefinition` is what a screen calls to show
 * problems before the button is pressed.
 *
 * The ability is `forms.deploy` with change access on the form. One deploy or publish of a form runs at a
 * time: a second start is refused, never queued behind the first.
 */
class DeployDraft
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
        return $this->start($by, $form);
    }

    /**
     * The same start with something for the operation's context: `DraftBatch` names its batch here.
     *
     * @param  array<string, mixed>  $context
     */
    public function start(Actor $by, Form $form, array $context = []): Operation
    {
        $this->models->validateUser($by->platformUser());
        CentralConnection::required();

        return $this->operations->start(
            OperationType::Deploy,
            $form,
            $by,
            context: $context,
            job: fn (Operation $operation) => DeployDraftJob::for($operation),
            within: fn () => self::refuseClosed($form),
        );
    }

    /**
     * Runs inside the starting transaction, with the form's lock just taken: the form is read again, so a
     * form closed since the caller loaded it is refused and the start rolls back.
     *
     * @throws DeployRefused
     */
    public static function refuseClosed(Form $form): void
    {
        $closedAt = $form->getConnection()->table('odk_forms')->where('id', $form->getKey())->lockForUpdate()->value('closed_at');

        if ($closedAt !== null) {
            throw DeployRefused::because(DeployRefused::FormClosed);
        }
    }
}
