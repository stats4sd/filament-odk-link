<?php

namespace Stats4sd\OdkLink\Core\Operations;

/**
 * A worker's proof that it owns a run. An exclusive handle carries the attempt it claimed, which fences out a
 * worker of an earlier claim; a shared handle (attempt null) only requires the run to be unfinished.
 */
final readonly class OperationHandle
{
    public function __construct(public int $operationId, public ?int $attempt) {}
}
