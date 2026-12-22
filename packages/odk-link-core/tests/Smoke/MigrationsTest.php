<?php

use Illuminate\Support\Facades\Schema;

it('runs the host and package migrations on the test connection', function (string $table) {
    expect(Schema::hasTable($table))->toBeTrue();
})->with(fn () => ['teams', 'users', 'media', ...odkTables()]);
