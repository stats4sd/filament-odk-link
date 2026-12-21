<?php

use Illuminate\Support\Facades\Route;
use Stats4sd\OdkLink\Core\Tests\Models\User;

/*
 * P2 / L84: the package no longer ships the route that let anyone make the platform call
 * ODK Central for a submission. Platform submission editing is deferred.
 */

it('does not register the submission update route', function () {
    expect(Route::has('submission.update'))->toBeFalse();
});

it('answers the old submission update URL with a 404 for a guest', function () {
    $this->get('/odk/submissions/1/update')->assertNotFound();
});

it('answers the old submission update URL with a 404 for a signed-in user', function () {
    $this->actingAs((new User)->forceFill(['id' => 1]));

    $this->get('/odk/submissions/1/update')->assertNotFound();
});
