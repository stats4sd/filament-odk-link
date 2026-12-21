<?php

namespace Stats4sd\OdkLink\Core\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Stats4sd\OdkLink\Core\Models\Operation;

/**
 * A run ended as failed: by its worker, by a dispatch error, or by timing out. Dispatched once per run, after
 * the closing transaction commits. Failure notifications hang off this event alone.
 */
final readonly class OperationFailed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public int $operationId,
        public string $type,
        public string $subjectType,
        public int $subjectId,
        public ?int $ownerId,
        public string $failureCode,
        public ?int $requestedBy,
    ) {}

    public static function for(Operation $operation): self
    {
        return new self(
            operationId: $operation->id,
            type: $operation->type->value,
            subjectType: $operation->subject_type,
            subjectId: $operation->subject_id,
            ownerId: $operation->owner_id,
            failureCode: (string) $operation->failure_code,
            requestedBy: $operation->requested_by,
        );
    }
}
