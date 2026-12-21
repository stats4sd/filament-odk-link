<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use LogicException;

/** A form build is the record of what was sent to ODK Central. Its identity, hashes, manifest and mapping never change. */
class BuildIsImmutable extends LogicException
{
    /** @param  list<string>  $attributes */
    public static function for(int | string | null $buildId, array $attributes): self
    {
        return new self("Form build [{$buildId}] is immutable; refused to change: " . implode(', ', $attributes) . '.');
    }
}
