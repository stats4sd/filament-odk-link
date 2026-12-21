<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Models\DataTable;
use Stats4sd\OdkLink\Filament\Tests\Models\Team;

it('runs on the connection named by the DB_CONNECTION environment variable', function () {
    expect(DB::connection()->getName())->toBe(env('DB_CONNECTION'));
});

it('enforces the foreign key from a core table to the host team table', function () {
    $missingTeamId = Team::create(['name' => 'Soil Survey Team'])->getKey() + 1;

    expect(fn () => DataTable::create(['name' => 'farms', 'label' => 'Farms', 'owner_id' => $missingTeamId]))
        ->toThrow(QueryException::class)
        ->and(DataTable::query()->count())->toBe(0);
});
