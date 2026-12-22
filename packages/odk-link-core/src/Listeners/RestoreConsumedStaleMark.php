<?php

namespace Stats4sd\OdkLink\Core\Listeners;

use Illuminate\Support\Facades\Log;
use Stats4sd\OdkLink\Core\Events\OperationFailed;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Operations\Redactor;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Throwable;

/**
 * Puts back the stale mark a build's snapshot took from a form when the deploy or publish that took it
 * fails, so the form reads as out of date again and the next batch picks it up.
 *
 * One place covers every way a run fails: in its job, by a killed worker, by a takeover and by the sweeper.
 * The mark is kept on the operation (`context.consumed_stale`) by the transaction that consumed it. Putting
 * it back twice changes nothing, and nothing thrown here changes the outcome of the run.
 */
class RestoreConsumedStaleMark
{
    public function __construct(private MarkFormsStale $stale, private Redactor $redactor) {}

    public function handle(OperationFailed $event): void
    {
        if (! in_array($event->type, [OperationType::Deploy->value, OperationType::Publish->value], true)
            || $event->subjectType !== MorphAliases::aliasFor(Form::class)) {
            return;
        }

        try {
            $consumed = Operation::query()->find($event->operationId)?->context['consumed_stale'] ?? null;

            if (is_array($consumed) && is_string($consumed['since'] ?? null) && is_string($consumed['reason'] ?? null)) {
                $this->stale->restore($event->subjectId, $consumed['since'], $consumed['reason']);
            }
        } catch (Throwable $exception) {
            Log::error('ODK Link could not put back the stale mark of a form after its deployment failed.', [
                'operation_id' => $event->operationId,
                'form_id' => $event->subjectId,
                'exception_class' => $exception::class,
                'detail' => $this->redactor->exception($exception),
            ]);
        }
    }
}
