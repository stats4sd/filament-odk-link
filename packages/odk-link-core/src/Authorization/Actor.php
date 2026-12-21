<?php

namespace Stats4sd\OdkLink\Core\Authorization;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Stats4sd\OdkLink\Core\Contracts\PlatformUser;

/** Who is asking: a platform user, or the system for scheduled and internal work. */
final readonly class Actor
{
    private function __construct(
        private (Model & PlatformUser) | null $user,
        public ?string $reason,
    ) {}

    public static function user(Model & PlatformUser $user): self
    {
        return new self($user, null);
    }

    /** For scheduled and internal work only. Never built from request input. */
    public static function system(string $reason): self
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A system actor needs a reason naming the scheduled or internal work it runs.');
        }

        return new self(null, $reason);
    }

    public function isSystem(): bool
    {
        return $this->user === null;
    }

    /** The user behind the actor. Null for a system actor. */
    public function platformUser(): (Model & PlatformUser) | null
    {
        return $this->user;
    }
}
