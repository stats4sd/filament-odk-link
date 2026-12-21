<?php

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

use function Pest\Laravel\artisan;

/*
 * L53 / L54: the app runs the package's migrations as published copies, with no hand-written patch, and
 * they roll back and re-run on their own.
 */

/** @return array<string, string> package file name => path of its published copy, in the order the migrator runs them */
function publishedPackageMigrations(): array
{
    return collect(File::files(database_path('migrations')))
        ->map(fn (SplFileInfo $file) => $file->getPathname())
        ->sort()
        ->mapWithKeys(fn (string $path) => [preg_replace('/^\d{4}_\d{2}_\d{2}_\d{6}_/', '', basename($path)) => $path])
        ->filter(fn (string $path, string $name) => preg_match('/^\d{3}_\w*odk_/', $name) === 1)
        ->all();
}

/** @return list<string> */
function referenceOdkTables(): array
{
    return collect(Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false))
        ->filter(fn (string $table) => str_starts_with($table, 'odk_'))
        ->values()
        ->all();
}

it('holds a byte-for-byte copy of every package migration, in the package order', function () {
    $packageFiles = collect(File::files(base_path('vendor/stats4sd/odk-link-core/database/migrations')))
        ->mapWithKeys(fn (SplFileInfo $file) => [$file->getFilename() => $file->getContents()])
        ->sortKeys();

    $publishedFiles = collect(publishedPackageMigrations())->map(fn (string $path) => File::get($path));

    expect($packageFiles)->toHaveCount(28)
        ->and($publishedFiles->keys()->all())->toBe($packageFiles->keys()->all())
        ->and($publishedFiles->all())->toBe($packageFiles->all());
});

it('orders the published package migrations after the host tables and the media table', function () {
    $ranBeforeThePackage = collect(File::files(database_path('migrations')))
        ->map(fn (SplFileInfo $file) => $file->getFilename())
        ->sort()
        ->takeUntil(fn (string $name) => str_contains($name, '_001_create_odk_languages_table'))
        ->implode(' ');

    expect($ranBeforeThePackage)
        ->toContain('create_users_table', 'create_teams_table', 'create_media_table')
        ->not->toContain('odk_');
});

it('migrates, rolls the published package migrations back and migrates again', function () {
    artisan('migrate:fresh')->assertSuccessful();
    expect(referenceOdkTables())->toHaveCount(27);
    DB::table('teams')->insert(['name' => 'Team that outlives the rollback']);

    artisan('migrate:rollback', ['--path' => array_values(publishedPackageMigrations()), '--realpath' => true])->assertSuccessful();

    expect(referenceOdkTables())->toBe([])
        ->and(Schema::hasTable('users'))->toBeTrue()
        ->and(Schema::hasTable('media'))->toBeTrue()
        ->and(DB::table('teams')->where('name', 'Team that outlives the rollback')->exists())->toBeTrue();

    artisan('migrate')->assertSuccessful();

    expect(referenceOdkTables())->toHaveCount(27);
})->after(function () {
    // MySQL commits on DDL, so the wrapping transaction no longer isolates this test: rebuild for the next one.
    RefreshDatabaseState::$migrated = false;
});
