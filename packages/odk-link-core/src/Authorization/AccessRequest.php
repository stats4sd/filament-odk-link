<?php

namespace Stats4sd\OdkLink\Core\Authorization;

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;

/** One question to the host's authoriser. Built by AccessGate only, so the owner is always the derived one. */
final readonly class AccessRequest
{
    public function __construct(
        public Ability $ability,
        public Access $access,
        /** The owner whose content is touched. Null means platform scope: shared rows and admin-only settings. */
        public (Model & FormOwner) | null $owner,
        /** The specific row, when there is one. Always set for retries, downloads and deletes. */
        public ?Model $subject = null,
    ) {}

    public function isOwnerContent(): bool
    {
        return $this->owner !== null;
    }
}
