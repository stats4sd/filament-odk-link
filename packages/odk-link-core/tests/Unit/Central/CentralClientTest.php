<?php

/*
 * C5 design, section 3.2 (L88, P20): the one path of every request to ODK Central. A dropped session is
 * recovered from once, a read is repeated a few times, a write is never repeated, every failure is typed, and
 * no secret reaches an exception or a log.
 */

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Stats4sd\OdkLink\Core\Central\CentralClient;
use Stats4sd\OdkLink\Core\Central\CentralExchange;
use Stats4sd\OdkLink\Core\Central\CentralFailure;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Operations\Redactor;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

function centralClient(): CentralClient
{
    return app(CentralClient::class);
}

/** The typed failure the call ends in. Fails the test when it does not throw one. */
function centralFailureOf(Closure $call): CentralRequestFailed
{
    try {
        $call();
    } catch (CentralRequestFailed $failed) {
        return $failed;
    }

    test()->fail('The call did not fail with CentralRequestFailed.');
}

/** What stops ODK Central answering in a way that a read may be repeated after, by name. */
dataset('no usable answer', [
    'a timeout' => [fn (FakeOdkCentral $central, string $method, string $route, int $times) => $central->timeOutNext($method, $route, $times), null],
    'a 502' => [fn (FakeOdkCentral $central, string $method, string $route, int $times) => $central->failNext($method, $route, 502, times: $times), 502],
    'a 503' => [fn (FakeOdkCentral $central, string $method, string $route, int $times) => $central->failNext($method, $route, 503, times: $times), 503],
    'a 504' => [fn (FakeOdkCentral $central, string $method, string $route, int $times) => $central->failNext($method, $route, 504, times: $times), 504],
    'a 408' => [fn (FakeOdkCentral $central, string $method, string $route, int $times) => $central->failNext($method, $route, 408, times: $times), 408],
]);

beforeEach(function () {
    $this->central = (new FakeOdkCentral)->hasProject(7, 'Synthetic Project')->fake();
});

it('sends an authenticated request to the versioned API and returns the decoded answer', function () {
    $project = centralClient()->get('/projects/7');

    expect($project['name'])->toBe('Synthetic Project');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://odk.test/v1/projects/7'
        && $request->method() === 'GET'
        && $request->hasHeader('Authorization', 'Bearer synthetic-session-1')
        && $request->hasHeader('Accept', 'application/json'));
});

it('signs in again once on a 401.2 and repeats the request', function () {
    centralClient()->get('/projects');
    $this->central->invalidateSessions();

    $project = centralClient()->get('/projects/7');

    expect($project['id'])->toBe(7)
        ->and($this->central->sessionsOpened())->toBe(2)
        ->and($this->central->requests('GET', '/projects/7'))->toHaveCount(2);
});

it('fails with central_authentication_failed when the request is refused again after signing in again', function () {
    $this->central->failNext('GET', '/projects/7', 401, 401.2, 'Could not authenticate with the provided credentials.', times: 2);

    $failed = centralFailureOf(fn () => centralClient()->get('/projects/7'));

    expect($failed->failure)->toBe(CentralFailure::AuthenticationFailed)
        ->and($failed->centralCode)->toBe('401.2')
        ->and($failed->outcomeUnknown)->toBeFalse()
        ->and($this->central->sessionsOpened())->toBe(2)
        ->and($this->central->requests('GET', '/projects/7'))->toHaveCount(2);
});

it('sends a write that was refused for its session once more, and ODK Central carries it out once', function () {
    centralClient()->get('/projects');
    $this->central->invalidateSessions();

    $created = centralClient()->post('/projects', ['name' => 'Synthetic Team Project']);

    expect($created['name'])->toBe('Synthetic Team Project')
        ->and($this->central->requests('POST', '/projects'))->toHaveCount(2)
        ->and(centralClient()->get('/projects'))->toHaveCount(2);
});

it('retries a GET at most three times with backoff', function (Closure $break, ?int $status) {
    Sleep::fake();
    $break($this->central, 'GET', '/projects/7', 3);

    $failed = centralFailureOf(fn () => centralClient()->get('/projects/7'));

    expect($failed->failure)->toBe($status === null ? CentralFailure::Unreachable : CentralFailure::Unavailable)
        ->and($failed->status)->toBe($status)
        ->and($failed->outcomeUnknown)->toBeFalse()
        ->and($this->central->requests('GET', '/projects/7'))->toHaveCount(3);

    Sleep::assertSequence([Sleep::for(250)->milliseconds(), Sleep::for(1000)->milliseconds()]);
})->with('no usable answer');

it('answers a GET that ODK Central serves on a later attempt', function (Closure $break) {
    Sleep::fake();
    $break($this->central, 'GET', '/projects/7', 2);

    expect(centralClient()->get('/projects/7')['id'])->toBe(7)
        ->and($this->central->requests('GET', '/projects/7'))->toHaveCount(3);
})->with('no usable answer');

it('sends a GET as often as odk.http.get_attempts allows', function () {
    Sleep::fake();
    config()->set('odk-link.odk.http.get_attempts', 2);
    $this->central->failNext('GET', '/projects/7', 503, times: 5);

    centralFailureOf(fn () => centralClient()->get('/projects/7'));

    expect($this->central->requests('GET', '/projects/7'))->toHaveCount(2);
});

it('waits as long as a 429 asks before repeating a GET, when that is five seconds or less', function () {
    Sleep::fake();
    $this->central->answerNext('GET', '/projects/7', 429, headers: ['Retry-After' => '2']);

    expect(centralClient()->get('/projects/7')['id'])->toBe(7);

    Sleep::assertSequence([Sleep::for(2000)->milliseconds()]);
});

it('does not repeat a GET after a 429 that asks for longer, or for nothing', function (array $headers) {
    Sleep::fake();
    $this->central->answerNext('GET', '/projects/7', 429, headers: $headers);

    $failed = centralFailureOf(fn () => centralClient()->get('/projects/7'));

    expect($failed->failure)->toBe(CentralFailure::Unavailable)
        ->and($failed->status)->toBe(429)
        ->and($this->central->requests('GET', '/projects/7'))->toHaveCount(1);

    Sleep::assertNeverSlept();
})->with([
    'a minute' => [['Retry-After' => '60']],
    'a date' => [['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT']],
    'no Retry-After' => [[]],
]);

it('does not repeat a GET that ODK Central answered with a 500', function () {
    Sleep::fake();
    $this->central->failNext('GET', '/projects/7', 500, times: 3);

    centralFailureOf(fn () => centralClient()->get('/projects/7'));

    expect($this->central->requests('GET', '/projects/7'))->toHaveCount(1);
});

it('never repeats a write', function (Closure $break, ?int $status) {
    Sleep::fake();
    $break($this->central, 'POST', '/projects', 3);

    $failed = centralFailureOf(fn () => centralClient()->post('/projects', ['name' => 'Synthetic Team Project']));

    expect($this->central->requests('POST', '/projects'))->toHaveCount(1)
        ->and($failed->outcomeUnknown)->toBeTrue()
        ->and($failed->status)->toBe($status)
        ->and($failed->getMessage())->toEndWith('POST /projects (outcome unknown)');

    Sleep::assertNeverSlept();
})->with('no usable answer');

it('says the outcome is unknown for a write whose answer was lost or was a server error, and for no other failure', function (Closure $arrange, Closure $call, bool $outcomeUnknown) {
    $arrange($this->central);

    expect(centralFailureOf(fn () => $call(centralClient()))->outcomeUnknown)->toBe($outcomeUnknown);
})->with([
    'a POST ODK Central carried out and whose answer was lost' => [fn (FakeOdkCentral $central) => $central->loseAnswerOf('POST', '/projects'), fn (CentralClient $client) => $client->post('/projects', ['name' => 'Lost']), true],
    'a POST answered 500' => [fn (FakeOdkCentral $central) => $central->failNext('POST', '/projects', 500), fn (CentralClient $client) => $client->post('/projects', ['name' => 'Failed']), true],
    'a PATCH answered 503' => [fn (FakeOdkCentral $central) => $central->failNext('PATCH', '/projects/7', 503), fn (CentralClient $client) => $client->patch('/projects/7', ['name' => 'Renamed']), true],
    'a DELETE that timed out' => [fn (FakeOdkCentral $central) => $central->timeOutNext('DELETE', '/projects/7'), fn (CentralClient $client) => $client->delete('/projects/7'), true],
    'an upload answered 502' => [fn (FakeOdkCentral $central) => $central->failNext('POST', '/projects/7/forms', 502), fn (CentralClient $client) => $client->upload('/projects/7/forms', workbookPath('template-v1.xlsx'), 'application/octet-stream'), true],
    'a POST answered 400' => [fn (FakeOdkCentral $central) => $central->failNext('POST', '/projects', 400, 400.8, 'Unexpected name value.'), fn (CentralClient $client) => $client->post('/projects', ['name' => '']), false],
    'a POST answered 409' => [fn (FakeOdkCentral $central) => $central->failNext('POST', '/projects', 409, 409.3, 'A resource already exists.'), fn (CentralClient $client) => $client->post('/projects', ['name' => 'Again']), false],
    'a POST answered 429' => [fn (FakeOdkCentral $central) => $central->failNext('POST', '/projects', 429), fn (CentralClient $client) => $client->post('/projects', ['name' => 'Too soon']), false],
    'a GET that was never answered' => [fn (FakeOdkCentral $central) => $central->timeOutNext('GET', '/projects', 3), function (CentralClient $client) {
        Sleep::fake();
        $client->get('/projects');
    }, false],
]);

it('names the failure of every status ODK Central can answer with', function (int $status, ?float $code, CentralFailure $failure) {
    Sleep::fake();
    $this->central->failNext('GET', '/projects/7', $status, $code, 'A synthetic problem.', times: 3);

    $failed = centralFailureOf(fn () => centralClient()->get('/projects/7'));

    expect($failed->failure)->toBe($failure)
        ->and($failed->status)->toBe($status)
        ->and($failed->centralCode)->toBe($code === null ? null : (string) $code)
        ->and($failed->centralMessage)->toBe($code === null ? null : 'A synthetic problem.')
        ->and($failed->userMessage())->toBe(__("odk-link::operations.failures.{$failure->value}"))
        ->and($failed->getMessage())->toBe("ODK Central request failed ({$failure->value}): GET /projects/7");
})->with([
    'forbidden' => [403, 403.1, CentralFailure::Forbidden],
    'not found' => [404, 404.1, CentralFailure::NotFound],
    'conflict' => [409, 409.3, CentralFailure::Conflict],
    'a bad request' => [400, 400.8, CentralFailure::Rejected],
    'an unprocessable request' => [422, 422.1, CentralFailure::Rejected],
    'not implemented' => [501, 501.5, CentralFailure::Unavailable],
    'a server error' => [500, 500.1, CentralFailure::Unavailable],
    'the page of a proxy that is down' => [503, null, CentralFailure::Unavailable],
    'too many requests' => [429, null, CentralFailure::Unavailable],
    'a request timeout' => [408, null, CentralFailure::Unavailable],
]);

it('reads no code and no message from an answer that is not JSON', function () {
    Sleep::fake();
    $this->central->failNext('GET', '/projects/7', 503, times: 3);

    $failed = centralFailureOf(fn () => centralClient()->get('/projects/7'));

    expect($failed->status)->toBe(503)
        ->and($failed->centralCode)->toBeNull()
        ->and($failed->centralMessage)->toBeNull()
        ->and($failed->central())->toBe(['status' => 503]);
});

it('keeps ODK Central\'s code as it wrote it, trailing zero included', function () {
    $this->central->answerNext('GET', '/projects/7', 400, '{"message":"A synthetic problem.","code":400.10}', ['Content-Type' => 'application/json']);

    expect(centralFailureOf(fn () => centralClient()->get('/projects/7'))->centralCode)->toBe('400.10');
});

it('fails with central_unexpected_response when a successful answer is not JSON', function () {
    $this->central->answerNext('GET', '/projects/7', 200, '<html><body>Welcome</body></html>', ['Content-Type' => 'text/html']);

    $failed = centralFailureOf(fn () => centralClient()->get('/projects/7'));

    expect($failed->failure)->toBe(CentralFailure::UnexpectedResponse)
        ->and($failed->status)->toBe(200)
        ->and($failed->outcomeUnknown)->toBeFalse();
});

it('accepts any successful answer to a delete', function () {
    centralClient()->delete('/projects/7');

    expect(centralFailureOf(fn () => centralClient()->get('/projects/7'))->failure)->toBe(CentralFailure::NotFound);
});

it('sets a connect and a total timeout on every request, the longer one for an upload', function () {
    config()->set('odk-link.odk.http', ['connect_timeout' => 3, 'timeout' => 11, 'upload_timeout' => 47, 'get_attempts' => 3]);
    $seen = [];
    // Every stub is handed each request with its options; this one only watches.
    Http::fake(function (Request $request, array $options) use (&$seen) {
        $seen[] = [$request->method() . ' ' . parse_url($request->url(), PHP_URL_PATH), $options['connect_timeout'] ?? null, $options['timeout'] ?? null];

        return null;
    });

    centralClient()->get('/projects');
    centralClient()->post('/projects', ['name' => 'Synthetic Team Project']);
    centralClient()->patch('/projects/7', ['name' => 'Renamed']);
    centralClient()->upload('/projects/7/forms', workbookPath('template-v1.xlsx'), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', ['publish' => 'false']);
    centralClient()->delete('/projects/7');

    expect($seen)->toBe([
        ['POST /v1/sessions', 3, 11],
        ['GET /v1/projects', 3, 11],
        ['POST /v1/projects', 3, 11],
        ['PATCH /v1/projects/7', 3, 11],
        ['POST /v1/projects/7/forms', 3, 47],
        ['DELETE /v1/projects/7', 3, 11],
    ]);
});

it('uses the default limits when the host\'s published config has none', function () {
    config()->set('odk-link.odk.http', null);
    $seen = [];
    Http::fake(function (Request $request, array $options) use (&$seen) {
        $seen[] = [$options['connect_timeout'] ?? null, $options['timeout'] ?? null];

        return null;
    });

    centralClient()->get('/projects');

    expect($seen)->toBe([[5, 30], [5, 30]]);
});

it('sends the bytes of the file, its content type, the query and the headers of an upload', function () {
    centralClient()->upload(
        '/projects/7/forms',
        workbookPath('template-v1.xlsx'),
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ['publish' => 'false', 'ignoreWarnings' => 'false'],
        ['X-XlsForm-FormId-Fallback' => 'synthetic_fallback'],
    );

    Http::assertSent(fn (Request $request) => $request->url() === 'https://odk.test/v1/projects/7/forms?publish=false&ignoreWarnings=false'
        && $request->method() === 'POST'
        && $request->body() === file_get_contents(workbookPath('template-v1.xlsx'))
        && $request->hasHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        && $request->hasHeader('X-XlsForm-FormId-Fallback', 'synthetic_fallback'));
});

it('keeps the password, the session token and an app-user token out of the exception and the log', function () {
    Log::spy();
    $appUserToken = str_repeat('a1b2', 16);
    $sessionToken = 'synthetic-session-1';
    $this->central->failNext(
        'GET',
        '/key/*',
        403,
        403.1,
        "Refused for Bearer {$sessionToken} of platform@odk.test with password secret at /v1/key/{$appUserToken}/projects/7?st={$appUserToken}.",
    );

    $failed = centralFailureOf(fn () => centralClient()->get("/key/{$appUserToken}/projects/7", ['st' => $appUserToken]));
    $everything = json_encode([$failed->getMessage(), $failed->path, $failed->centralMessage, (string) $failed, $failed->toOperationFailure()->central]);

    expect($failed->path)->toBe('/key/[redacted]/projects/7')
        ->and($failed->getPrevious())->toBeNull()
        ->and($everything)->not->toContain($appUserToken, $sessionToken, 'platform@odk.test', 'secret', '?st=');

    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($appUserToken, $sessionToken) {
        $logged = json_encode([$message, $context]);

        return $message === 'ODK Central request failed'
            && $context['method'] === 'GET'
            && $context['path'] === '/key/[redacted]/projects/7'
            && $context['status'] === 403
            && $context['central_code'] === '403.1'
            && $context['failure'] === 'central_forbidden'
            && $context['attempts'] === 1
            && ! str_contains($logged, $appUserToken)
            && ! str_contains($logged, $sessionToken)
            && ! str_contains($logged, 'platform@odk.test')
            && ! str_contains($logged, 'secret');
    });
    Log::shouldNotHaveReceived('error');
});

it('logs what stopped a request arriving without the address it was sent to', function () {
    Log::spy();
    $transport = new ConnectionException('cURL error 28: Operation timed out after 30001 milliseconds (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://odk.test/v1/projects?st=synthetic-secret-in-a-query');

    $failed = CentralExchange::failed(app(Redactor::class), 'GET', '/projects', null, $transport, 3);

    expect($failed->failure)->toBe(CentralFailure::Unreachable)
        ->and($failed->getPrevious())->toBeNull();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context['failure'] === 'central_unreachable'
        && $context['attempts'] === 3
        && $context['reason'] === 'cURL error 28: Operation timed out after 30001 milliseconds (see [address])'
        && ! str_contains(json_encode($context), 'synthetic-secret-in-a-query'));
});

it('logs nothing for a request that succeeds', function () {
    centralClient()->get('/projects');
    Log::spy();

    centralClient()->get('/projects/7');

    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('info');
});
