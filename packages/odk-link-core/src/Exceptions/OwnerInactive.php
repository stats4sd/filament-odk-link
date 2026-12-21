<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

/** The owner is no longer active, so its content can be viewed and no longer changed. */
class OwnerInactive extends AccessDenied
{
    public static function for(string $ownerName): self
    {
        return new self("{$ownerName} is no longer active, so its content cannot be changed.");
    }
}
