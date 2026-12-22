<?php

namespace Stats4sd\OdkLink\Core\Database;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Exceptions\HostNotConfigured;

/**
 * Table and key names of the host's owner and user models, for the foreign keys the package migrations create.
 *
 * Call it from `up()` only. A `down()` must not depend on host configuration: dropping a table drops its
 * foreign keys. Every method validates the host table first and throws HostNotConfigured, so a migration
 * that names a host table fails before it creates anything.
 */
final class HostTables
{
    private const array OWNER = ['config' => 'form_owner', 'env' => 'ODK_FORM_OWNER_MODEL', 'role' => 'owner', 'example' => 'your Team model'];

    private const array USER = ['config' => 'user_model', 'env' => 'ODK_USER_MODEL', 'role' => 'user', 'example' => 'your User model'];

    public static function ownerTable(): string
    {
        return self::resolve(self::OWNER)['table'];
    }

    public static function ownerKeyName(): string
    {
        return self::resolve(self::OWNER)['key'];
    }

    public static function userTable(): string
    {
        return self::resolve(self::USER)['table'];
    }

    public static function userKeyName(): string
    {
        return self::resolve(self::USER)['key'];
    }

    /**
     * @param  array{config: string, env: string, role: string, example: string}  $host
     * @return array{table: string, key: string}
     */
    private static function resolve(array $host): array
    {
        $configKey = "odk-link.models.{$host['config']}";
        $class = config($configKey);

        if (! is_string($class) || $class === '') {
            throw HostNotConfigured::configMissing($configKey, $host['env'], $host['role'], $host['example']);
        }

        if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            throw HostNotConfigured::notAModel($configKey, $class);
        }

        $model = new $class;
        $table = $model->getTable();
        $keyName = $model->getKeyName();

        if (! Schema::hasTable($table)) {
            throw HostNotConfigured::tableMissing($host['role'], $table);
        }

        $keyColumn = collect(Schema::getColumns($table))->firstWhere('name', $keyName);
        $keyType = $keyColumn['type'] ?? 'no such column';

        if (($keyColumn['type_name'] ?? null) !== 'bigint' || ! str_contains($keyType, 'unsigned')) {
            throw HostNotConfigured::keyNotUnsignedBigInteger($host['role'], $table, $keyName, $keyType);
        }

        return ['table' => $table, 'key' => $keyName];
    }
}
