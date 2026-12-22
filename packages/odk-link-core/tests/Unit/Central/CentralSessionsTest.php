<?php

/*
 * C5 design, section 3.2 (L88, P6): the platform's session on ODK Central. One sign-in serves every request
 * until ODK Central ends the session, the token is kept encrypted, and a token of one server or account is
 * never used for another. Replaces the three cases of the old OdkLinkServiceTest, which asserted the single
 * `odk-token` cache key.
 */

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Stats4sd\OdkLink\Core\Central\CentralConnection;
use Stats4sd\OdkLink\Core\Central\CentralFailure;
use Stats4sd\OdkLink\Core\Central\CentralSessions;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

function sessions(): CentralSessions
{
    return app(CentralSessions::class);
}

it('signs in once with the platform account and serves every later request from the cache', function () {
    $central = (new FakeOdkCentral)->acceptOnly('platform@odk.test', 'secret')->fake();
    $connection = CentralConnection::required();

    $tokens = [sessions()->token($connection), sessions()->token($connection), sessions()->token($connection)];

    expect(array_unique($tokens))->toBe(['synthetic-session-1'])
        ->and($central->sessionsOpened())->toBe(1);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://odk.test/v1/sessions'
        && $request->method() === 'POST'
        && $request['email'] === 'platform@odk.test'
        && $request['password'] === 'secret');
});

it('never uses the token of one server or account for another', function () {
    $central = (new FakeOdkCentral)->fake();
    $platform = CentralConnection::required();
    $otherServer = new CentralConnection('https://other-odk.test', 'platform@odk.test', 'secret');
    $otherAccount = new CentralConnection('https://odk.test', 'second@odk.test', 'secret');

    $tokens = [sessions()->token($platform), sessions()->token($otherServer), sessions()->token($otherAccount)];

    expect($tokens)->toBe(['synthetic-session-1', 'synthetic-session-2', 'synthetic-session-3'])
        ->and($central->sessionsOpened())->toBe(3)
        ->and(sessions()->token($platform))->toBe('synthetic-session-1')
        ->and(sessions()->token($otherAccount))->toBe('synthetic-session-3')
        ->and(Cache::has('odk-token'))->toBeFalse();
});

it('keeps the token encrypted in the cache', function () {
    (new FakeOdkCentral)->fake();
    $connection = CentralConnection::required();

    $token = sessions()->token($connection);
    $stored = Cache::get(sessions()->cacheKey($connection));

    expect($stored)->toBeString()
        ->not->toContain($token)
        ->and(decrypt($stored, false))->toBe($token)
        ->and(sessions()->cacheKey($connection))->toBe("odk-link:central:session:{$connection->key()}");
});

it('keeps the session until five minutes before ODK Central ends it', function () {
    // The fake's sessions end a day after they are opened.
    $this->freezeTime();
    $central = (new FakeOdkCentral)->fake();
    $connection = CentralConnection::required();
    sessions()->token($connection);

    $this->travel(24 * 60 - 6)->minutes();
    sessions()->token($connection);

    expect($central->sessionsOpened())->toBe(1);

    $this->travel(2)->minutes();
    sessions()->token($connection);

    expect($central->sessionsOpened())->toBe(2);
});

it('keeps the session for twelve hours when ODK Central does not say when it ends', function (array $answer) {
    Http::fake(['https://odk.test/v1/sessions' => Http::response($answer)]);
    $connection = CentralConnection::required();
    sessions()->token($connection);

    $this->travel(11)->hours();
    sessions()->token($connection);
    Http::assertSentCount(1);

    $this->travel(2)->hours();
    sessions()->token($connection);
    Http::assertSentCount(2);
})->with([
    'no expiresAt' => [['token' => 'synthetic-token']],
    'an expiresAt that is not a time' => [['token' => 'synthetic-token', 'expiresAt' => 'soon']],
]);

it('signs in once when two callers report the same refused token', function () {
    $central = (new FakeOdkCentral)->fake();
    $connection = CentralConnection::required();
    $refused = sessions()->token($connection);
    $central->invalidateSessions();

    $first = sessions()->renew($connection, $refused);
    $second = sessions()->renew($connection, $refused);

    expect($first)->toBe('synthetic-session-2')
        ->and($second)->toBe($first)
        ->and($central->sessionsOpened())->toBe(2);
});

it('fails at once with central_authentication_failed when ODK Central refuses the account', function () {
    Sleep::fake();
    $central = (new FakeOdkCentral)->acceptOnly('platform@odk.test', 'another password')->fake();

    expect(fn () => sessions()->token(CentralConnection::required()))
        ->toThrow(function (CentralRequestFailed $failed) {
            expect($failed->failure)->toBe(CentralFailure::AuthenticationFailed)
                ->and($failed->status)->toBe(401)
                ->and($failed->centralCode)->toBe('401.2')
                ->and($failed->getMessage())->toBe('ODK Central request failed (central_authentication_failed): POST /sessions');
        })
        ->and($central->requests('POST', '/sessions'))->toHaveCount(1);

    Sleep::assertNeverSlept();
});

it('repeats the sign-in when ODK Central does not answer, as it would a read', function () {
    Sleep::fake();
    $central = (new FakeOdkCentral)->fake();
    $central->failNext('POST', '/sessions', 503, times: 2);

    expect(sessions()->token(CentralConnection::required()))->toBe('synthetic-session-1')
        ->and($central->requests('POST', '/sessions'))->toHaveCount(3);
});

it('fails with central_unexpected_response when the answer carries no token', function () {
    Http::fake(['https://odk.test/v1/sessions' => Http::response(['csrf' => 'synthetic'])]);

    expect(fn () => sessions()->token(CentralConnection::required()))
        ->toThrow(fn (CentralRequestFailed $failed) => expect($failed->failure)->toBe(CentralFailure::UnexpectedResponse));
});

it('logs a sign-in with the host name only', function () {
    Log::spy();
    (new FakeOdkCentral)->fake();

    sessions()->token(CentralConnection::required());

    Log::shouldHaveReceived('info')->once()->with('Signed in to ODK Central', ['host' => 'odk.test']);
});

it('signs in again after the session is forgotten, and when the stored token cannot be decrypted', function () {
    $central = (new FakeOdkCentral)->fake();
    $connection = CentralConnection::required();
    sessions()->token($connection);

    sessions()->forget($connection);
    sessions()->token($connection);
    Cache::put(sessions()->cacheKey($connection), 'written under another application key', 60);
    sessions()->token($connection);

    expect($central->sessionsOpened())->toBe(3);
});
