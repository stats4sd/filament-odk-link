<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;

/** A form cannot be made from the template. The message is safe to show and names no owner. */
class TemplateNotAvailable extends RuntimeException
{
    public const string WITHDRAWN = 'withdrawn';

    public const string NOT_IMPORTED = 'not_imported';

    public const string NOT_ELIGIBLE = 'not_eligible';

    public function __construct(private readonly string $reason)
    {
        parent::__construct((string) __("odk-link::import.refusals.{$reason}"));
    }

    public static function because(string $reason): self
    {
        return new self($reason);
    }

    /** `withdrawn`, `not_imported` or `not_eligible`. */
    public function reason(): string
    {
        return $this->reason;
    }
}
