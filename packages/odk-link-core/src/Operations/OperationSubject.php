<?php

namespace Stats4sd\OdkLink\Core\Operations;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;
use Stats4sd\OdkLink\Core\Support\MorphAliases;

/**
 * The stored identity of an operation's subject.
 *
 * A package model is stored under its morph alias. The host's owner is stored under the literal `odk_owner`,
 * because host models are never put in the morph map: mapping the owner class would change its morph class in
 * the host's own tables.
 */
final class OperationSubject
{
    public const string OWNER = 'odk_owner';

    /** @return array{0: string, 1: int} */
    public static function of(Model $subject): array
    {
        if (! $subject->exists) {
            throw new InvalidArgumentException('An operation subject must be a saved row; received an unsaved ' . $subject::class . '.');
        }

        $ownerClass = app(ConfiguredModels::class)->formOwnerClass();

        if ($subject instanceof $ownerClass) {
            return [self::OWNER, (int) $subject->getKey()];
        }

        if (! MorphAliases::has($subject::class)) {
            throw new InvalidArgumentException('An operation subject must be an ODK Link model or the configured owner; received ' . $subject::class . '.');
        }

        return [MorphAliases::aliasFor($subject::class), (int) $subject->getKey()];
    }
}
