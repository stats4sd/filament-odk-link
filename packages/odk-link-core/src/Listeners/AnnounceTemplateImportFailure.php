<?php

namespace Stats4sd\OdkLink\Core\Listeners;

use Illuminate\Contracts\Events\Dispatcher;
use Stats4sd\OdkLink\Core\Events\OperationFailed;
use Stats4sd\OdkLink\Core\Events\TemplateImportFailed;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Support\MorphAliases;

/**
 * Turns the failure of a template import into its domain event. One place covers every way a run fails: in
 * its job, at dispatch, by a takeover and by the sweeper. It never notifies: the failure notification hangs
 * off `OperationFailed` itself.
 */
class AnnounceTemplateImportFailure
{
    public function __construct(private Dispatcher $events) {}

    public function handle(OperationFailed $event): void
    {
        if ($event->type !== OperationType::TemplateImport->value || $event->subjectType !== MorphAliases::aliasFor(Template::class)) {
            return;
        }

        $revisionId = Operation::query()->find($event->operationId)?->context['revision_id'] ?? null;

        $this->events->dispatch(new TemplateImportFailed(
            templateId: $event->subjectId,
            revisionId: is_numeric($revisionId) ? (int) $revisionId : null,
            operationId: $event->operationId,
            failureCode: $event->failureCode,
            requestedBy: $event->requestedBy,
        ));
    }
}
