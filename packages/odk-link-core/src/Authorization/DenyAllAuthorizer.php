<?php

namespace Stats4sd\OdkLink\Core\Authorization;

use Stats4sd\OdkLink\Core\Contracts\OdkLinkAuthorizer;
use Stats4sd\OdkLink\Core\Contracts\PlatformUser;

/** The default: a host that configures nothing can do nothing. */
class DenyAllAuthorizer implements OdkLinkAuthorizer
{
    public function allows(?PlatformUser $actor, AccessRequest $request): bool
    {
        return false;
    }
}
