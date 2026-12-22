<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Tests\Support\ChangesSchema;

use function Pest\Laravel\artisan;

uses(ChangesSchema::class);

/*
 * F39 / L54: in the old schema several `down()` methods dropped the wrong table, so a rollback failed on
 * MySQL. Each migration now creates and drops exactly one table, and 028 removes the cyclic pointers first.
 */
it('migrates, rolls the package migrations back and migrates again', function () {
    artisan('migrate:fresh')->assertSuccessful();
    expect(existingOdkTables())->toHaveCount(27);
    DB::table('teams')->insert(['name' => 'Team that outlives the rollback']);

    rollBackPackageMigrations();

    expect(existingOdkTables())->toBe([])
        ->and(DB::table('migrations')->where('migration', 'like', '%odk%')->count())->toBe(0)
        ->and(Schema::hasTable('users'))->toBeTrue()
        ->and(Schema::hasTable('media'))->toBeTrue()
        ->and(DB::table('teams')->where('name', 'Team that outlives the rollback')->exists())->toBeTrue();

    artisan('migrate')->assertSuccessful();

    expect(existingOdkTables())->toEqualCanonicalizing(odkTables());
});
