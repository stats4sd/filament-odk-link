<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;
use Stats4sd\OdkLink\Core\Host\Precondition;

/** An action was asked to run while something it needs is missing. Carries the same code and message as `odk-link:check`. */
class MissingPrecondition extends RuntimeException
{
    public function __construct(public readonly Precondition $precondition)
    {
        parent::__construct($precondition->message);
    }

    public static function because(Precondition $precondition): self
    {
        return new self($precondition);
    }

    public function preconditionCode(): string
    {
        return $this->precondition->code;
    }
}
