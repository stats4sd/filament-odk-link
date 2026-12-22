<?php

use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

it('has one model for each of the 27 package tables', function () {
    $tables = array_map(fn (string $modelClass) => (new $modelClass)->getTable(), array_values(MorphAliases::MAP));

    expect($tables)->toEqualCanonicalizing(odkTables());
});

it('instantiates each model and resolves an existing table', function (string $model) {
    $instance = new $model;

    expect($instance)->toBeInstanceOf($model)
        ->and(Schema::hasTable($instance->getTable()))->toBeTrue();
})->with(fn () => array_values(MorphAliases::MAP));

it('persists a team via its factory', function () {
    $team = Team::factory()->create();

    expect($team->exists)->toBeTrue()
        ->and($team->name)->not->toBeEmpty()
        ->and(Team::query()->count())->toBe(1);
});
