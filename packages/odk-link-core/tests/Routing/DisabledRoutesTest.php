<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Stats4sd\OdkLink\Core\Actions\DownloadFile;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Routing\DisabledRoutesTestCase;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;
use Stats4sd\OdkLink\Core\Tests\Support\StoredFiles;

uses(DisabledRoutesTestCase::class, RefreshDatabase::class);

it('registers no route when the host disables them, and the headless action still serves a granted user', function () {
    Storage::fake('local');
    $owner = Team::factory()->create();
    [$ability, $storeFor] = StoredFiles::owningModels()['a form build workbook'];
    [$media] = $storeFor($owner);
    $member = User::create(['name' => 'Granted member']);
    GrantTable::install()->grant($member, $ability, Access::View, $owner);

    expect(Route::has('odk-link.files.download'))->toBeFalse();

    $this->actingAs($member)->get("/odk-link/files/{$media->uuid}")->assertNotFound();

    expect(app(DownloadFile::class)->handle(Actor::user($member), $media)->getStatusCode())->toBe(200);
});
