<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

/**
 * The owner a caller named is not the owner of the row it acts on: a forged or stale owner id.
 *
 * The message names neither owner, because it reaches the caller in the 403 response.
 */
class OwnerMismatch extends AccessDenied
{
    public static function forgedOwner(): self
    {
        return new self('The row does not belong to the owner named in the request.');
    }

    public static function ownerNotFound(): self
    {
        return new self('The owner of the row no longer exists.');
    }
}
