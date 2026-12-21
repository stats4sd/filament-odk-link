<?php

use App\Models\User;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

/*
 * P2 / L84: the host no longer inherits the package route that let anyone make the platform
 * call ODK Central for a submission.
 */

it('does not register the submission update route', function () {
    expect(Route::has('submission.update'))->toBeFalse();
});

it('answers the old submission update URL with a 404 for a guest', function () {
    get('/odk/submissions/1/update')->assertNotFound();
});

it('answers the old submission update URL with a 404 for a signed-in user', function () {
    actingAs(User::factory()->create());

    get('/odk/submissions/1/update')->assertNotFound();
});
