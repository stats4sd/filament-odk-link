<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

/*
 * Harness proof (Part C, C1): the test connection enforces the foreign keys in
 * the package schema. Under the previous SQLite harness both statements below
 * succeeded, because foreign keys were off.
 */

it('rejects a row whose foreign key points at a missing parent', function () {
    $insertOrphanedModule = fn () => DB::table('odk_modules')->insert([
        'template_id' => 999_999,
        'key' => 'orphan',
        'label' => 'Orphan',
    ]);

    expect($insertOrphanedModule)->toThrow(
        fn (QueryException $exception) => expect($exception->getCode())->toBe('23000')
    );
    expect(DB::table('odk_modules')->count())->toBe(0);
});

it('rejects deleting a parent row that a restricting foreign key still references', function () {
    $owner = Team::createQuietly(['name' => 'Referenced owner']);
    DB::table('odk_data_tables')->insert(['name' => 'households', 'label' => 'Households', 'owner_id' => $owner->id]);

    $deleteReferencedOwner = fn () => DB::table('teams')->where('id', $owner->id)->delete();

    expect($deleteReferencedOwner)->toThrow(
        fn (QueryException $exception) => expect($exception->getCode())->toBe('23000')
    );
    expect(DB::table('teams')->where('id', $owner->id)->exists())->toBeTrue();
});
