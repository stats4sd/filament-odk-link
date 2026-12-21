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
    $insertOrphanedModule = fn () => DB::table('xlsform_modules')->insert([
        'xlsform_template_id' => 999_999,
        'name' => 'orphan',
        'label' => 'Orphan',
    ]);

    expect($insertOrphanedModule)->toThrow(
        fn (QueryException $exception) => expect($exception->getCode())->toBe('23000')
    );
    expect(DB::table('xlsform_modules')->count())->toBe(0);
})->skip(restoreIn('C2a schema stage', 'C2a', 'harness proof: retarget from xlsform_modules and datasets to the new odk_ tables'));

it('rejects deleting a parent row that a restricting foreign key still references', function () {
    $owner = Team::createQuietly(['name' => 'Referenced owner']);
    DB::table('datasets')->insert(['name' => 'households', 'owner_id' => $owner->id]);

    $deleteReferencedOwner = fn () => DB::table('teams')->where('id', $owner->id)->delete();

    expect($deleteReferencedOwner)->toThrow(
        fn (QueryException $exception) => expect($exception->getCode())->toBe('23000')
    );
    expect(DB::table('teams')->where('id', $owner->id)->exists())->toBeTrue();
})->skip(restoreIn('C2a schema stage', 'C2a', 'harness proof: retarget from xlsform_modules and datasets to the new odk_ tables'));
