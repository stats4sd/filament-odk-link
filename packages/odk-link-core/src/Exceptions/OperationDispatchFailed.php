<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The run was recorded but its job could not be queued. The row is closed as failed and its lock released, so
 * the caller may start again. The message is safe to show; the cause is on the operation, redacted.
 */
class OperationDispatchFailed extends RuntimeException
{
    public function __construct(public readonly int $operationId, ?Throwable $previous = null)
    {
        parent::__construct(__('odk-link::operations.failures.dispatch_failed'), previous: $previous);
    }
}
