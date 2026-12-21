<?php

namespace Stats4sd\OdkLink\Core\Contracts;

use Stats4sd\OdkLink\Core\Authorization\AccessRequest;

/**
 * The host's answer to "may this user do this". The core asks once per request and never reuses an answer:
 * a grant at platform scope (no owner) says nothing about an owner's content.
 */
interface OdkLinkAuthorizer
{
    public function allows(?PlatformUser $actor, AccessRequest $request): bool;
}
