<?php

use Database\Seeders\DatabaseSeeder;
use Database\Seeders\OdkLinkSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Stats4sd\OdkLink\Core\Host\HostConfiguration;
use Stats4sd\OdkLink\Core\Models\Language;

use function Pest\Laravel\artisan;
use function Pest\Laravel\seed;

/*
 * F29, F31 / L74: this app has done only the documented setup. It passes the package check after
 * migrating and installing languages, with nothing else seeded and no global unguarding.
 */

it('has a valid host configuration as published', function () {
    expect(HostConfiguration::problems())->toBe([])
        ->and(config('odk-link.storage.disk'))->toBe('odk-link')
        ->and(config('filesystems.disks.odk-link.root'))->toBe(storage_path('app/odk-link'))
        ->and(config('filesystems.disks.odk-link.serve'))->toBeFalse()
        ->and(Storage::disk('odk-link')->providesTemporaryUrls())->toBeFalse();
});

it('passes the check after migrating and installing languages, with nothing else seeded', function () {
    artisan('odk-link:install-languages')->assertSuccessful();

    artisan('odk-link:check')
        ->expectsOutputToContain('ODK Link is ready')
        ->assertExitCode(0);

    expect(Language::query()->count())->toBe(183)
        ->and(DB::table('users')->count() + DB::table('teams')->count() + DB::table('odk_templates')->count())->toBe(0);
});

it('fails the check and names the missing step before languages are installed', function () {
    artisan('odk-link:check')
        ->expectsOutputToContain('[languages.none] No languages are installed. Run: php artisan odk-link:install-languages')
        ->assertExitCode(1);
});

it('fails the check and names each fault of a misconfigured host', function () {
    config()->set('odk-link.storage.disk', 'public');
    config()->set('odk-link.contracts.role_resolver', 'App\OdkLink\ReferenceRoleResolver');

    artisan('odk-link:check')
        ->expectsOutputToContain('[storage.disk.public] odk-link.storage.disk [public] is publicly readable.')
        ->expectsOutputToContain('[config.legacy.contracts.role_resolver] Remove odk-link.contracts.role_resolver from config/odk-link.php')
        ->assertExitCode(1);
});

it('installs the languages through the package seeder, and seeding twice adds nothing', function () {
    seed(OdkLinkSeeder::class);
    seed(DatabaseSeeder::class);
    seed(DatabaseSeeder::class);

    expect(Language::query()->count())->toBe(183);

    artisan('odk-link:check')->assertExitCode(0);
});

it('never unguards models globally', function () {
    $offenders = [];

    foreach (['app', 'bootstrap', 'config', 'database', 'routes'] as $directory) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($directory), FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && ! str_contains($file->getPathname(), 'bootstrap/cache') && preg_match('/\bunguard\s*\(|\$guarded\s*=\s*\[\s*\]/', file_get_contents($file->getPathname()))) {
                $offenders[] = $file->getPathname();
            }
        }
    }

    expect($offenders)->toBe([])
        ->and(Model::isUnguarded())->toBeFalse();
});
