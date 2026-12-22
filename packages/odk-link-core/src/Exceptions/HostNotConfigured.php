<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;

/** The host's owner or user model cannot be used as a foreign key target by the package migrations. */
class HostNotConfigured extends RuntimeException
{
    public static function configMissing(string $configKey, string $envKey, string $role, string $example): self
    {
        return new self("{$configKey} is not set. Set {$envKey} to your {$role} model (for example {$example}) before running the odk-link migrations.");
    }

    public static function notAModel(string $configKey, string $class): self
    {
        return new self("{$configKey} [{$class}] is not an Eloquent model class.");
    }

    public static function tableMissing(string $role, string $table): self
    {
        return new self("The {$role} table [{$table}] does not exist. Run the migration that creates it before the odk-link migrations.");
    }

    /** Key 0 is reserved for shared rows on the owner key only, so only the owner message says so. */
    public static function keyNotUnsignedBigInteger(string $role, string $table, string $keyName, string $foundType): self
    {
        $reason = $role === 'owner' ? 'ODK Link reserves owner key 0 for shared rows and does not support' : 'ODK Link does not support';

        return new self("The {$role} key [{$table}.{$keyName}] must be an unsigned big integer; found [{$foundType}]. {$reason} UUID or ULID {$role} keys.");
    }
}
