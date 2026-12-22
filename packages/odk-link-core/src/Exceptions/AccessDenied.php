<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;

/** The host did not grant the request. Uncaught, Laravel answers 403. */
class AccessDenied extends AuthorizationException
{
    public static function to(Ability $ability, Access $access): self
    {
        return new self("You are not allowed to {$access->value} this ({$ability->value}).");
    }

    public static function unknownActor(): self
    {
        return new self('You are not allowed to do this: the signed-in user is not a platform user.');
    }
}
