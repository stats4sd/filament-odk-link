<?php

use Illuminate\Support\Facades\Artisan;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;
use Symfony\Component\Console\Command\Command;

// `odk-link:install` ends with the check, which asks ODK Central about the configured account (C5).
beforeEach(fn () => (new FakeOdkCentral)->hasProject(1)->fake());

it('registers exactly the package commands in the literal list', function () {
    $packageCommands = collect(Artisan::all())
        ->filter(fn (Command $command, string $name) => str_starts_with($name, 'odk-link:')
            || str_starts_with($name, 'odk:')
            || str_starts_with($command::class, 'Stats4sd\\OdkLink\\'))
        ->keys()
        ->sort()
        ->values()
        ->all();

    expect($packageCommands)->toBe(['odk-link:check', 'odk-link:close-expired-operations', 'odk-link:install', 'odk-link:install-languages']);
});

it('no longer registers a removed command', function (string $signature) {
    expect(Artisan::all())->not->toHaveKey($signature);
})->with([
    'odk:trs',
    'odk:test-csv-media-generation',
    'odk:get-submissions-quietly',
    'odk:poll-for-odk-data',
    'app:update-xlsform-drafts',
    'app:generate-submissions',
]);

it('installs on a host that is not configured yet, and says what is missing instead of failing', function () {
    $published = config_path('odk-link.php');
    $migrationsBefore = glob(database_path('migrations/*.php'));
    config()->set('odk-link.models.form_owner', null);
    config()->set('odk-link.models.user_model', null);

    try {
        $this->artisan('odk-link:install')
            ->expectsConfirmation('Would you like to run the migrations now?', 'no')
            ->expectsOutputToContain('[owner_model.missing] odk-link.models.form_owner is not set.')
            ->expectsOutputToContain('[user_model.missing] odk-link.models.user_model is not set.')
            ->assertSuccessful();

        expect(Language::query()->count())->toBe(0);
    } finally {
        @unlink($published);
        array_map(unlink(...), array_diff(glob(database_path('migrations/*.php')), $migrationsBefore));
    }
});

it('installs with the config file and whatever migrations the package lists, without migrating unasked', function () {
    $published = config_path('odk-link.php');
    $migrationsBefore = glob(database_path('migrations/*.php'));

    try {
        $this->artisan('odk-link:install')
            ->expectsConfirmation('Would you like to run the migrations now?', 'no')
            ->expectsOutputToContain('Installed 183 languages.')
            ->expectsOutputToContain('ODK Link is ready')
            ->assertSuccessful();

        expect($published)->toBeFile()
            ->and(Language::query()->count())->toBe(183);
    } finally {
        // The Testbench skeleton is shared by every test, so leave nothing published in it.
        @unlink($published);
        array_map(unlink(...), array_diff(glob(database_path('migrations/*.php')), $migrationsBefore));
    }
});
