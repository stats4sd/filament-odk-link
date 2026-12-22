<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;

/**
 * The worker no longer owns the run: it finished, timed out and was closed, or was claimed again. The worker
 * must stop without writing. It is never a failure of the run that replaced it.
 */
class OperationSuperseded extends RuntimeException
{
    public function __construct(public readonly int $operationId)
    {
        parent::__construct("Operation {$operationId} is no longer owned by this worker.");
    }
}
