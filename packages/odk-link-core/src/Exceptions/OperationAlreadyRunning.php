<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Another run holds the lock on the subject. The message is safe to show.
 *
 * The holder's id is null when it could not be read: the start waited on another connection's uncommitted
 * start, or the holder changed hands on every attempt.
 */
class OperationAlreadyRunning extends RuntimeException
{
    public function __construct(public readonly ?int $operationId, ?Throwable $previous = null)
    {
        parent::__construct(__('odk-link::operations.refusals.already_running'), previous: $previous);
    }

    public static function heldBy(?int $operationId, ?Throwable $previous = null): self
    {
        return new self($operationId, $previous);
    }
}
