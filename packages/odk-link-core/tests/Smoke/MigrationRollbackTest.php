<?php

use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Tests\Support\ChangesSchema;

use function Pest\Laravel\artisan;

uses(ChangesSchema::class);

/*
 * F39: several `down()` methods drop the wrong table (003, 008, 027, 031) and
 * 023 drops one of its three, so `migrate:rollback` fails on MySQL. C2 replaces
 * the schema; this is its regression test and must be restored there.
 */
it('migrates, rolls back and migrates again', function () {
    artisan('migrate:fresh')->assertSuccessful();

    artisan('migrate:rollback')->assertSuccessful();
    expect(Schema::getTableListing(schemaQualified: false))->toBe(['migrations']);

    artisan('migrate')->assertSuccessful();
    expect(Schema::hasTable('xlsforms'))->toBeTrue();
})->skip(restoreIn('C2a schema stage', 'F39 / L54', 'no package migrations exist between the removal and the new schema; assert odk_forms'));
