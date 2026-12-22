<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;

/**
 * A deploy, a publish or the reading of a draft's test address was refused for a reason the user can see
 * and act on, before anything was queued or sent. The message is safe to show and names no owner.
 */
class DeployRefused extends RuntimeException
{
    /** The form is closed: it takes no new draft and no new version. */
    public const string FormClosed = 'form_closed';

    /** The form has no current draft on ODK Central to test: never deployed, out of date, or closed. */
    public const string DraftNotCurrent = 'draft_not_current';

    public const array Reasons = [self::FormClosed, self::DraftNotCurrent];

    public function __construct(private readonly string $reason)
    {
        parent::__construct((string) __("odk-link::forms.refusals.{$reason}"));
    }

    public static function because(string $reason): self
    {
        return new self($reason);
    }

    /** One of `Reasons`. */
    public function reason(): string
    {
        return $this->reason;
    }
}
