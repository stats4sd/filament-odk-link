<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Stats4sd\OdkLink\Core\Tests\Routing\CustomRoutesTestCase;

uses(CustomRoutesTestCase::class, RefreshDatabase::class);

it('registers the download route under the host\'s prefix and middleware', function () {
    $route = Route::getRoutes()->getByName('odk-link.files.download');

    expect($route->uri())->toBe('surveys/files-api/files/{uuid}')
        ->and($route->gatherMiddleware())->toBe(['web', 'auth', 'throttle:30,1']);

    $this->get('/odk-link/files/' . Str::uuid())->assertNotFound();
});
