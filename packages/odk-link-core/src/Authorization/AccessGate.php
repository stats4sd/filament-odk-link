<?php

namespace Stats4sd\OdkLink\Core\Authorization;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Contracts\OdkLinkAuthorizer;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;

/**
 * The single entry point for actions, jobs, the download route and the UI.
 *
 * The owner is derived from the row, never trusted from the caller. Nothing is remembered between calls,
 * so an answer for platform scope is never reused for an owner's content.
 */
final class AccessGate
{
    public function __construct(
        private Container $container,
        private ConfiguredModels $models,
    ) {}

    /**
     * False when the host denies the request or the owner is inactive. A forged owner still throws:
     * it is never a state a screen should quietly hide.
     *
     * @throws OwnerMismatch
     */
    public function allows(Actor $actor, Ability $ability, Access $access, ?Model $subject = null, (Model & FormOwner) | null $owner = null): bool
    {
        try {
            return $this->decide($actor, $ability, $access, $subject, $owner);
        } catch (OwnerInactive) {
            return false;
        }
    }

    /** @throws AccessDenied|OwnerMismatch|OwnerInactive */
    public function authorize(Actor $actor, Ability $ability, Access $access, ?Model $subject = null, (Model & FormOwner) | null $owner = null): void
    {
        if (! $this->decide($actor, $ability, $access, $subject, $owner)) {
            throw AccessDenied::to($ability, $access);
        }
    }

    /** @throws OwnerMismatch|OwnerInactive */
    private function decide(Actor $actor, Ability $ability, Access $access, ?Model $subject, (Model & FormOwner) | null $claimedOwner): bool
    {
        $owner = $this->resolveOwner($subject, $this->models->validateOwner($claimedOwner));

        if ($access === Access::Change && $owner !== null && ! $owner->isActiveOwner()) {
            throw OwnerInactive::for($owner->ownerName());
        }

        if ($actor->isSystem()) {
            return true;
        }

        return $this->container->make(OdkLinkAuthorizer::class)
            ->allows($actor->platformUser(), new AccessRequest($ability, $access, $owner, $subject));
    }

    /**
     * The owner of the subject wins. A claimed owner is only used when the subject has none of its own:
     * no subject at all, or a shared row on which the claimed owner's content is touched.
     *
     * @throws OwnerMismatch
     */
    private function resolveOwner(?Model $subject, (Model & FormOwner) | null $claimedOwner): (Model & FormOwner) | null
    {
        if ($subject === null) {
            return $claimedOwner;
        }

        $ownerClass = $this->models->formOwnerClass();

        if ($subject instanceof $ownerClass) {
            $subjectOwnerId = $subject->getKey();
        } elseif ($subject instanceof Owned) {
            $subjectOwnerId = $subject->ownerId();
        } else {
            throw new InvalidArgumentException('The access gate cannot derive an owner from ' . $subject::class . ': a subject must be an ODK Link model or the configured owner.');
        }

        if ($subjectOwnerId === null) {
            return $claimedOwner;
        }

        if ($claimedOwner !== null) {
            if ((string) $claimedOwner->getKey() !== (string) $subjectOwnerId) {
                throw OwnerMismatch::forgedOwner();
            }

            return $claimedOwner;
        }

        if ($subject instanceof $ownerClass) {
            return $subject;
        }

        return $ownerClass::query()->find($subjectOwnerId) ?? throw OwnerMismatch::ownerNotFound();
    }
}
