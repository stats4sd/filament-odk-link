<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;

/**
 * Something a user asked for an app user is not allowed. The message is safe to show: it names no owner and
 * never holds a token.
 */
class AppUserRefused extends RuntimeException
{
    public const string DisplayNameInvalid = 'display_name_invalid';

    public const string DisplayNameTaken = 'display_name_taken';

    public const string SharedHasEveryForm = 'shared_has_every_form';

    public const string Revoked = 'revoked';

    public const string NotAvailable = 'not_available';

    public const array Reasons = [
        self::DisplayNameInvalid,
        self::DisplayNameTaken,
        self::SharedHasEveryForm,
        self::Revoked,
        self::NotAvailable,
    ];

    public function __construct(private readonly string $reason)
    {
        parent::__construct((string) __("odk-link::access.refusals.{$reason}"));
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
