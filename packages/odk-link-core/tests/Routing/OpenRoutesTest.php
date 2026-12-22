<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Routing\OpenRoutesTestCase;
use Stats4sd\OdkLink\Core\Tests\Support\StoredFiles;

uses(OpenRoutesTestCase::class, RefreshDatabase::class);

it('still refuses a guest when the host removed the auth middleware from the route', function () {
    Storage::fake('local');
    Route::get('login', fn () => 'Sign in')->name('login');
    [$media] = StoredFiles::owningModels()['a submission attachment'][1](Team::factory()->create());

    expect(Route::getRoutes()->getByName('odk-link.files.download')->gatherMiddleware())->toBe(['web']);

    $this->get("/odk-link/files/{$media->uuid}")->assertRedirect('/login');
    $this->getJson("/odk-link/files/{$media->uuid}")->assertUnauthorized();
});
