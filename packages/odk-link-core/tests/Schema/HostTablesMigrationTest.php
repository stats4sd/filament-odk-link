<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Database\HostTables;
use Stats4sd\OdkLink\Core\Exceptions\HostNotConfigured;
use Stats4sd\OdkLink\Core\Tests\Support\ChangesSchema;
use Stats4sd\OdkLink\Core\Tests\Support\HostDouble;

use function Pest\Laravel\artisan;

uses(ChangesSchema::class);

/** Statically valid: Eloquent reports an incrementing integer key. Only the column in the database is a UUID. */
class HostModelWithUuidKey extends HostDouble
{
    protected $table = 'uuid_host_rows';
}

it('refuses a host key that is not an unsigned big integer', function (string $configKey, string $message, Closure $resolveKeyName) {
    Schema::create('uuid_host_rows', function (Blueprint $table) {
        $table->uuid('id')->primary();
    });
    config()->set($configKey, HostModelWithUuidKey::class);

    expect($resolveKeyName)->toThrow(fn (HostNotConfigured $exception) => expect($exception->getMessage())->toBe($message));
})->with([
    'owner, whose key 0 is reserved for shared rows' => [
        'odk-link.models.form_owner',
        'The owner key [uuid_host_rows.id] must be an unsigned big integer; found [char(36)]. ODK Link reserves owner key 0 for shared rows and does not support UUID or ULID owner keys.',
        fn () => HostTables::ownerKeyName(),
    ],
    'user, with no sentence about a reserved key' => [
        'odk-link.models.user_model',
        'The user key [uuid_host_rows.id] must be an unsigned big integer; found [char(36)]. ODK Link does not support UUID or ULID user keys.',
        fn () => HostTables::userKeyName(),
    ],
]);

it('stops at the first migration that needs the owner table, before creating its table', function () {
    rollBackPackageMigrations();
    config()->set('odk-link.models.form_owner', null);

    expect(fn () => artisan('migrate')->run())->toThrow(HostNotConfigured::class, 'odk-link.models.form_owner is not set.');

    expect(existingOdkTables())->toBe(['odk_languages']);
});

it('stops at the first migration that needs any host table when only the user model is missing', function () {
    rollBackPackageMigrations();
    config()->set('odk-link.models.user_model', null);

    expect(fn () => artisan('migrate')->run())->toThrow(HostNotConfigured::class, 'odk-link.models.user_model is not set.');

    expect(existingOdkTables())->toBe(['odk_languages']);
});

it('rolls every package migration back with the host models no longer configured', function () {
    config()->set('odk-link.models.form_owner', null);
    config()->set('odk-link.models.user_model', null);

    rollBackPackageMigrations();

    expect(existingOdkTables())->toBe([])
        ->and(Schema::hasTable('teams'))->toBeTrue()
        ->and(Schema::hasTable('users'))->toBeTrue();
});
