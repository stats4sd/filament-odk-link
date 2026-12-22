<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\CentralConnection;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OperationDispatchFailed;
use Stats4sd\OdkLink\Core\Forms\Build\DraftBatch;
use Stats4sd\OdkLink\Core\Forms\Build\DraftBatchResult;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;

/**
 * Queues a deploy for each form of a template whose draft is missing or out of date, for an administrator
 * after an import: one operation per form, as `DeployDraft` starts it. Nothing is resolved or sent in the
 * request.
 *
 * Each form is authorised by its own start (`forms.deploy`, change access on the form). A form the actor may
 * not deploy, an inactive owner's included, is reported in the result and never thrown: the others go on.
 */
class DeployTemplateDrafts
{
    public function __construct(
        private ConfiguredModels $models,
        private DraftBatch $batch,
    ) {}

    /**
     * @param  bool  $onlyChanged  False also starts a deploy for a form whose draft is current.
     *
     * @throws MissingPrecondition ODK Central is not configured; nothing is started
     * @throws OperationDispatchFailed one run could not be queued; the forms before it are queued
     */
    public function handle(Actor $by, Template $template, bool $onlyChanged = true): DraftBatchResult
    {
        $this->models->validateUser($by->platformUser());
        CentralConnection::required();

        return $this->batch->start($by, Form::query()->where('template_id', $template->getKey()), $onlyChanged, reportDenied: true);
    }
}
