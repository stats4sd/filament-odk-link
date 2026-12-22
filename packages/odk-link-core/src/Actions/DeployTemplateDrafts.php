<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\CentralConnection;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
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
 * The ability is `templates.publish` with change access on the template, as for `DistributeTemplate`: the
 * result names forms of every owner, so it is not given to an actor who may not act across owners. Each form
 * is then authorised by its own start (`forms.deploy`, change access on the form). A form the actor may not
 * deploy, an inactive owner's included, is reported in the result and never thrown: the others go on.
 */
class DeployTemplateDrafts
{
    public function __construct(
        private AccessGate $gate,
        private ConfiguredModels $models,
        private DraftBatch $batch,
    ) {}

    /**
     * @param  bool  $onlyChanged  False also starts a deploy for a form whose draft is current.
     *
     * @throws AccessDenied
     * @throws MissingPrecondition ODK Central is not configured; nothing is started
     * @throws OperationDispatchFailed one run could not be queued; the forms before it are queued
     */
    public function handle(Actor $by, Template $template, bool $onlyChanged = true): DraftBatchResult
    {
        $this->models->validateUser($by->platformUser());
        $this->gate->authorize($by, Ability::TemplatesPublish, Access::Change, $template);
        CentralConnection::required();

        return $this->batch->start($by, Form::query()->where('template_id', $template->getKey()), $onlyChanged, reportDenied: true);
    }
}
