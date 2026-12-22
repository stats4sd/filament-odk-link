<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;
use Stats4sd\OdkLink\Core\Host\HostEnvironment;
use Stats4sd\OdkLink\Core\Host\Precondition;

/**
 * The host's configuration or tables cannot be used by the package. Thrown with every static problem at
 * once by HostConfiguration, and with one database problem by a package migration.
 */
class HostNotConfigured extends RuntimeException
{
    /** @var list<Precondition> */
    public array $problems = [];

    /** @param  list<Precondition>  $problems */
    public static function because(array $problems): self
    {
        $lines = array_map(fn (Precondition $problem) => "- [{$problem->code}] {$problem->message}", $problems);

        $exception = new self("ODK Link is not configured:\n" . implode("\n", $lines));
        $exception->problems = $problems;

        return $exception;
    }

    public static function tableMissing(string $role, string $table): self
    {
        $problem = HostEnvironment::hostTableMissing($role, $table);

        $exception = new self("{$problem->message} Run the migration that creates it before the odk-link migrations.");
        $exception->problems = [$problem];

        return $exception;
    }

    /** Key 0 is reserved for shared rows on the owner key only, so only the owner message says so. */
    public static function keyNotUnsignedBigInteger(string $role, string $table, string $keyName, string $foundType): self
    {
        $reason = $role === 'owner' ? 'ODK Link reserves owner key 0 for shared rows and does not support' : 'ODK Link does not support';

        return new self("The {$role} key [{$table}.{$keyName}] must be an unsigned big integer; found [{$foundType}]. {$reason} UUID or ULID {$role} keys.");
    }
}
