<?php

namespace Stats4sd\OdkLink\Core\Forms;

use Carbon\CarbonImmutable;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;
use Stats4sd\OdkLink\Core\Operations\OperationType;

/** The newest deploy or publish of a form, when it failed and nothing has succeeded since. */
final readonly class LastFailure
{
    /** @param  array<string, scalar|null>  $params  For the sentence. */
    public function __construct(
        public int $operationId,
        public OperationType $type,
        public string $code,
        public array $params,
        public ?CarbonImmutable $at,
    ) {}

    /** The short sentence a user sees. Never an exception message. */
    public function message(): string
    {
        return OperationFailure::messageFor($this->code, $this->params);
    }
}
