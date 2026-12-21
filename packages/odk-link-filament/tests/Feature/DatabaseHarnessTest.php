<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Models\OdkLink\Dataset;
use Stats4sd\OdkLink\Filament\Tests\Models\Team;

it('runs on the connection named by the DB_CONNECTION environment variable', function () {
    expect(DB::connection()->getName())->toBe(env('DB_CONNECTION'));
});

it('enforces the foreign key from a core table to the host team table', function () {
    $missingTeamId = Team::create(['name' => 'Soil Survey Team'])->getKey() + 1;

    expect(fn () => Dataset::create(['name' => 'farms', 'owner_id' => $missingTeamId]))
        ->toThrow(QueryException::class);
})->skip(restoreIn('C2a models stage', 'C2a', 'harness proof: retarget from Dataset to a new model with an owner foreign key'));
