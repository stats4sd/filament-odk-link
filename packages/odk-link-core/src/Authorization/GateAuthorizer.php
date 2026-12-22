<?php

namespace Stats4sd\OdkLink\Core\Authorization;

use Illuminate\Contracts\Auth\Access\Gate;
use Stats4sd\OdkLink\Core\Contracts\OdkLinkAuthorizer;
use Stats4sd\OdkLink\Core\Contracts\PlatformUser;

/**
 * Opt-in adapter to Laravel's gate: asks the ability `odk-link.{ability}` with the request as its argument.
 * An undefined gate denies.
 *
 * It is not the default because a host's blanket `Gate::before()` answers these abilities too, and would
 * then grant changes to every owner's content without the host having said so.
 */
class GateAuthorizer implements OdkLinkAuthorizer
{
    public const string PREFIX = 'odk-link.';

    public function __construct(private Gate $gate) {}

    public function allows(?PlatformUser $actor, AccessRequest $request): bool
    {
        if ($actor === null) {
            return false;
        }

        return $this->gate->forUser($actor)->allows(self::PREFIX . $request->ability->value, [$request]);
    }
}
