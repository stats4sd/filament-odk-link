<?php

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Models\AppUser;

it('encrypts the token at rest and reads it back', function () {
    $appUser = AppUser::factory()->create();

    $appUser->forceFill(['token' => 'central-app-user-token'])->save();

    $stored = DB::table('odk_app_users')->where('id', $appUser->getKey())->value('token');

    expect($stored)->not->toContain('central-app-user-token')
        ->and(Crypt::decryptString($stored))->toBe('central-app-user-token')
        ->and($appUser->fresh()->token)->toBe('central-app-user-token');
});

it('leaves the token out of the serialised app user', function () {
    $appUser = AppUser::factory()->create();
    $appUser->forceFill(['token' => 'central-app-user-token'])->save();

    expect($appUser->fresh()->toArray())->not->toHaveKey('token')
        ->and($appUser->fresh()->toJson())->not->toContain('central-app-user-token');
});

it('does not accept a token through mass assignment', function () {
    $appUser = AppUser::factory()->create();

    $appUser->fill(['token' => 'injected-token', 'display_name' => 'Enumerator 7'])->save();

    expect($appUser->fresh())
        ->token->toBeNull()
        ->display_name->toBe('Enumerator 7');
});
