<?php

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Database\HostTables;
use Stats4sd\OdkLink\Core\Exceptions\HostNotConfigured;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;

/*
 * F39: a migration that needs a host table says what is wrong with the host configuration. The conditions
 * that need DDL to reproduce are in HostTablesMigrationTest.
 */

class HostModelWithoutTable extends Model
{
    protected $table = 'absent_host_rows';
}

dataset('host models', [
    'owner' => ['odk-link.models.form_owner', 'ODK_FORM_OWNER_MODEL', 'owner', 'your Team model', fn () => HostTables::ownerTable()],
    'user' => ['odk-link.models.user_model', 'ODK_USER_MODEL', 'user', 'your User model', fn () => HostTables::userTable()],
]);

it('reads the table and key names from the configured models', function () {
    expect(HostTables::ownerTable())->toBe((new Team)->getTable())
        ->and(HostTables::ownerKeyName())->toBe('id')
        ->and(HostTables::userTable())->toBe((new User)->getTable())
        ->and(HostTables::userKeyName())->toBe('id');
});

it('names the config key and env variable when the model is not set', function (string $configKey, string $envKey, string $role, string $example, Closure $resolveTable) {
    config()->set($configKey, null);

    expect($resolveTable)->toThrow(
        HostNotConfigured::class,
        "{$configKey} is not set. Set {$envKey} to your {$role} model (for example {$example}) before running the odk-link migrations.",
    );
})->with('host models');

it('names a configured class that is not an Eloquent model', function (string $class, string $configKey, string $envKey, string $role, string $example, Closure $resolveTable) {
    config()->set($configKey, $class);

    expect($resolveTable)->toThrow(HostNotConfigured::class, "{$configKey} [{$class}] is not an Eloquent model class.");
})->with(['a class that does not exist' => 'App\Models\Missing', 'a class that is not a model' => stdClass::class])->with('host models');

it('names the host table when it has not been migrated', function (string $configKey, string $envKey, string $role, string $example, Closure $resolveTable) {
    config()->set($configKey, HostModelWithoutTable::class);

    expect($resolveTable)->toThrow(
        HostNotConfigured::class,
        "The {$role} table [absent_host_rows] does not exist. Run the migration that creates it before the odk-link migrations.",
    );
})->with('host models');
