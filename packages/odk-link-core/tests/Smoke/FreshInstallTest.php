<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Tests\Support\ChangesSchema;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;
use Stats4sd\OdkLink\Core\Tests\Support\HostDouble;

uses(ChangesSchema::class);

/*
 * F29, F31 / L74: a host that has done only the documented setup (configure, migrate, install languages)
 * passes the check with nothing else seeded, and a host that has missed a step is told which one.
 */

class UserModelWithoutTable extends HostDouble
{
    protected $table = 'absent_users';
}

// The check asks ODK Central about the configured account and platform project (C5).
beforeEach(fn () => (new FakeOdkCentral)->hasProject(1)->fake());

it('passes the check after migrating and installing languages, with nothing else seeded', function () {
    $this->artisan('migrate:fresh')->assertSuccessful();
    $this->artisan('odk-link:install-languages')->assertSuccessful();

    $this->artisan('odk-link:check')
        ->expectsOutputToContain('ODK Link is ready')
        ->assertExitCode(0);

    $rowsOutsideLanguages = collect(odkTables())
        ->reject(fn (string $table) => $table === 'odk_languages')
        ->sum(fn (string $table) => DB::table($table)->count());

    expect($rowsOutsideLanguages)->toBe(0)
        ->and(DB::table('teams')->count() + DB::table('users')->count() + DB::table('media')->count())->toBe(0);
});

it('fails the check and names the language install when no language is installed', function () {
    $this->artisan('odk-link:check')
        ->expectsOutputToContain('[languages.none] No languages are installed. Run: php artisan odk-link:install-languages')
        ->assertExitCode(1);
});

it('prints the static problems first and fails', function () {
    Language::factory()->create();
    config()->set('odk-link.models.form_owner', null);
    config()->set('odk-link.storage.disk', 'public');

    $this->artisan('odk-link:check')
        ->expectsOutputToContain('[owner_model.missing] odk-link.models.form_owner is not set. Set ODK_FORM_OWNER_MODEL to your owner model.')
        ->expectsOutputToContain('[storage.disk.public] odk-link.storage.disk [public] is publicly readable. Workbooks and submission files need a private disk.')
        ->expectsOutputToContain('ODK Link is not ready')
        ->assertExitCode(1);
});

it('fails the check naming each missing table', function () {
    rollBackPackageMigrations();
    Schema::drop('media');
    config()->set('odk-link.models.user_model', UserModelWithoutTable::class);

    $this->artisan('odk-link:check')
        ->expectsOutputToContain('[tables.user] The user table [absent_users] does not exist.')
        ->expectsOutputToContain('[tables.media] The media table is missing. Run: php artisan vendor:publish --tag=medialibrary-migrations && php artisan migrate')
        ->expectsOutputToContain('[tables.odk] ODK Link tables are missing: ' . implode(', ', odkTables()) . '. Run: php artisan vendor:publish --tag=odk-link-migrations && php artisan migrate')
        ->assertExitCode(1);
});

it('names the owner table when it is missing', function () {
    config()->set('odk-link.models.form_owner', UserModelWithoutTable::class);

    $this->artisan('odk-link:check')
        ->expectsOutputToContain('[tables.owner] The owner table [absent_users] does not exist.')
        ->assertExitCode(1);
});

it('warns without failing about Central, a sync queue and a public media default', function () {
    Language::factory()->create();
    config()->set('odk-link.odk.url', null);
    config()->set('odk-link.odk.password', '');
    config()->set('queue.default', 'sync');
    config()->set('media-library.disk_name', 'public');

    $this->artisan('odk-link:check')
        ->expectsOutputToContain('[central.url] ODK_URL is not set. Template checks, deploys and pulls will be refused until it is.')
        ->expectsOutputToContain('[central.credentials] ODK_USERNAME or ODK_PASSWORD is not set. Template checks, deploys and pulls will be refused until both are.')
        ->expectsOutputToContain('[queue.sync] The queue connection is sync. Operations will run inside the request.')
        ->expectsOutputToContain('[storage.media_default_public] The media library\'s default disk is public. ODK Link stores its own files on [local] regardless.')
        ->expectsOutputToContain('ODK Link is ready (4 warnings).')
        ->assertExitCode(0);
});

it('reports no warning on a fully configured host', function () {
    Language::factory()->create();
    config()->set('queue.default', 'database');
    config()->set('queue.connections.database.retry_after', 660);
    config()->set('media-library.disk_name', 'local');

    $this->artisan('odk-link:check')
        ->expectsOutputToContain('ODK Link is ready (0 warnings).')
        ->doesntExpectOutputToContain('WARNING')
        ->assertExitCode(0);
});
