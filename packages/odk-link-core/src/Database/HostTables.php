<?php

namespace Stats4sd\OdkLink\Core\Database;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Exceptions\HostNotConfigured;
use Stats4sd\OdkLink\Core\Host\HostConfiguration;

/**
 * Table and key names of the host's owner and user models, for the foreign keys the package migrations create.
 *
 * Call it from `up()` only. A `down()` must not depend on host configuration: dropping a table drops its
 * foreign keys. Every method first asserts the whole host configuration (HostConfiguration, every problem
 * listed at once), then checks the host table itself, and throws HostNotConfigured, so a migration that
 * names a host table fails before it creates anything.
 */
final class HostTables
{
    public static function ownerTable(): string
    {
        return self::resolve('form_owner', 'owner')['table'];
    }

    public static function ownerKeyName(): string
    {
        return self::resolve('form_owner', 'owner')['key'];
    }

    public static function userTable(): string
    {
        return self::resolve('user_model', 'user')['table'];
    }

    public static function userKeyName(): string
    {
        return self::resolve('user_model', 'user')['key'];
    }

    /** @return array{table: string, key: string} */
    private static function resolve(string $configKey, string $role): array
    {
        HostConfiguration::assertValid();

        /** @var class-string<Model> $class */
        $class = config("odk-link.models.{$configKey}");

        $model = new $class;
        $table = $model->getTable();
        $keyName = $model->getKeyName();

        if (! Schema::hasTable($table)) {
            throw HostNotConfigured::tableMissing($role, $table);
        }

        $keyColumn = collect(Schema::getColumns($table))->firstWhere('name', $keyName);
        $keyType = $keyColumn['type'] ?? 'no such column';

        if (($keyColumn['type_name'] ?? null) !== 'bigint' || ! str_contains($keyType, 'unsigned')) {
            throw HostNotConfigured::keyNotUnsignedBigInteger($role, $table, $keyName, $keyType);
        }

        return ['table' => $table, 'key' => $keyName];
    }
}
