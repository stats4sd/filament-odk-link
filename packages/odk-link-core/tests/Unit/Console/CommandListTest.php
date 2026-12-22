<?php

use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Command\Command;

it('registers exactly the package commands in the literal list', function () {
    $packageCommands = collect(Artisan::all())
        ->filter(fn (Command $command, string $name) => str_starts_with($name, 'odk-link:')
            || str_starts_with($name, 'odk:')
            || str_starts_with($command::class, 'Stats4sd\\OdkLink\\'))
        ->keys()
        ->sort()
        ->values()
        ->all();

    expect($packageCommands)->toBe(['odk-link:install']);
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

it('installs with the config file and whatever migrations the package lists, without migrating unasked', function () {
    $published = config_path('odk-link.php');
    $migrationsBefore = glob(database_path('migrations/*.php'));

    try {
        $this->artisan('odk-link:install')
            ->expectsConfirmation('Would you like to run the migrations now?', 'no')
            ->assertSuccessful();

        expect($published)->toBeFile();
    } finally {
        // The Testbench skeleton is shared by every test, so leave nothing published in it.
        @unlink($published);
        array_map(unlink(...), array_diff(glob(database_path('migrations/*.php')), $migrationsBefore));
    }
});
