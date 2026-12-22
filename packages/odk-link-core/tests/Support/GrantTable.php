<?php

namespace Stats4sd\OdkLink\Core\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessRequest;
use Stats4sd\OdkLink\Core\Contracts\OdkLinkAuthorizer;
use Stats4sd\OdkLink\Core\Contracts\PlatformUser;

/**
 * The host authoriser of the package suites: a table of grants per user. The package itself ships only the
 * deny-all default and the gate adapter.
 *
 * A grant names one scope exactly. A grant at platform scope (no owner) does not answer for an owner, and a
 * grant for one owner does not answer for another.
 */
class GrantTable implements OdkLinkAuthorizer
{
    /** @var array<string, true> */
    private array $grants = [];

    /** @var list<AccessRequest> Every request the core asked, in order. */
    public array $requests = [];

    /** Binds a fresh table as the host authoriser. */
    public static function install(): self
    {
        $table = new self;

        app()->instance(OdkLinkAuthorizer::class, $table);

        return $table;
    }

    /**
     * @param  Ability|list<Ability>|null  $abilities  Null grants all abilities.
     * @param  Access|list<Access>  $access
     * @param  Model|null  $owner  Null grants at platform scope only.
     */
    public function grant(Model $user, Ability | array | null $abilities, Access | array $access, ?Model $owner = null): static
    {
        $abilities = $abilities instanceof Ability ? [$abilities] : $abilities;

        foreach ($abilities ?? Ability::cases() as $ability) {
            foreach (is_array($access) ? $access : [$access] as $oneAccess) {
                $this->grants[$this->key($user->getKey(), $owner?->getKey(), $ability, $oneAccess)] = true;
            }
        }

        return $this;
    }

    public function allows(?PlatformUser $actor, AccessRequest $request): bool
    {
        $this->requests[] = $request;

        if ($actor === null) {
            return false;
        }

        return isset($this->grants[$this->key($actor->getAuthIdentifier(), $request->owner?->getKey(), $request->ability, $request->access)]);
    }

    private function key(mixed $userId, mixed $ownerId, Ability $ability, Access $access): string
    {
        return implode('|', [$userId, $ownerId ?? 'platform', $ability->value, $access->value]);
    }
}
