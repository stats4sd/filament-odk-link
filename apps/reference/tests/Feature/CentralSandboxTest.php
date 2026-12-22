<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Central\Support\CentralExchanges;
use Tests\Central\Support\CentralSandbox;

/**
 * The safety rules of the real-Central helper, proved against a faked HTTP client.
 * This says nothing about a live Central: tests/Central does that, on request.
 */
function fakedCentralSandbox(): CentralSandbox
{
    Http::preventStrayRequests();

    $sandbox = new CentralSandbox('https://central.test', 'tester@example.org', 'secret');
    $sandbox->authenticate();

    return $sandbox;
}

it('deletes only the project it created', function () {
    Http::fake([
        'central.test/v1/sessions' => Http::response(['token' => 'session-token']),
        'central.test/v1/projects' => fn (Request $request) => Http::response(['id' => 7, 'name' => $request['name']]),
        'central.test/v1/projects/7' => fn (Request $request) => $request->method() === 'DELETE'
            ? Http::response(['success' => true])
            : Http::response(['id' => 7, 'name' => CentralSandbox::ProjectPrefix.'still-there']),
    ]);
    $sandbox = fakedCentralSandbox();

    $project = $sandbox->createDisposableProject();
    $sandbox->deleteCreatedProjects();
    $sandbox->deleteCreatedProjects();

    expect($project['name'])->toStartWith(CentralSandbox::ProjectPrefix);
    Http::assertSentCount(4);
    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
        && $request->url() === 'https://central.test/v1/projects/7'
        && $request->hasHeader('Authorization', 'Bearer session-token'));
});

it('refuses to delete a created project whose name no longer carries the disposable prefix', function () {
    Http::fake([
        'central.test/v1/sessions' => Http::response(['token' => 'session-token']),
        'central.test/v1/projects' => Http::response(['id' => 7, 'name' => CentralSandbox::ProjectPrefix.'renamed-later']),
        'central.test/v1/projects/7' => Http::response(['id' => 7, 'name' => 'Household survey 2026']),
    ]);
    $sandbox = fakedCentralSandbox();
    $sandbox->createDisposableProject();

    expect(fn () => $sandbox->deleteCreatedProjects())->toThrow(RuntimeException::class, 'Refusing to delete Central project 7');
    Http::assertNotSent(fn (Request $request) => $request->method() === 'DELETE');
});

it('sends no delete when it created nothing', function () {
    Http::fake(['central.test/v1/sessions' => Http::response(['token' => 'session-token'])]);
    $sandbox = fakedCentralSandbox();

    $sandbox->deleteCreatedProjects();

    Http::assertSentCount(1);
});

it('refuses to delete a project it was told to track whose name does not carry the disposable prefix', function () {
    Http::fake([
        'central.test/v1/sessions' => Http::response(['token' => 'session-token']),
        'central.test/v1/projects/12' => Http::response(['id' => 12, 'name' => 'Household survey 2026']),
    ]);
    $sandbox = fakedCentralSandbox();
    $sandbox->track(12);

    expect(fn () => $sandbox->deleteCreatedProjects())->toThrow(RuntimeException::class, 'Refusing to delete Central project 12');
    Http::assertNotSent(fn (Request $request) => $request->method() === 'DELETE');
});

it('names only the projects that carry the disposable prefix', function () {
    Http::fake([
        'central.test/v1/sessions' => Http::response(['token' => 'session-token']),
        'central.test/v1/projects' => Http::response([
            ['id' => 3, 'name' => 'Household survey 2026'],
            ['id' => 4, 'name' => CentralSandbox::ProjectPrefix.' - Synthetic Team'],
        ]),
    ]);

    expect(fakedCentralSandbox()->disposableProjects())->toBe([['id' => 4, 'name' => CentralSandbox::ProjectPrefix.' - Synthetic Team']]);
});

it('records an answer without a token, a session, an account or the server\'s name', function () {
    $token = str_repeat('aB3$', 16);
    $directory = sys_get_temp_dir().'/odk-link-e2e-record-'.uniqid();
    mkdir($directory);
    Http::fake([
        'central.test/version.txt' => Http::response('v0.0.0-synthetic'),
        'central.test/v1/sessions' => Http::response(['token' => 'session-token', 'csrf' => 'csrf-value']),
        'central.test/v1/projects/7/app-users' => Http::response([['id' => 101, 'displayName' => 'Synthetic Device', 'token' => $token]]),
        'central.test/v1/key/*' => Http::response('<xforms><downloadUrl>https://central.test/v1/key/'.rawurlencode($token).'/projects/7/forms/a.xml</downloadUrl><by>tester@example.org</by></xforms>', 200, ['Content-Type' => 'text/xml']),
    ]);
    Http::preventStrayRequests();
    $sandbox = new CentralSandbox('https://central.test', 'tester@example.org', 'secret');
    $exchanges = CentralExchanges::listen($sandbox, $directory);

    $sandbox->authenticate();
    $sandbox->appUsers(7);
    $sandbox->asAppUser($token)->get('projects/7/formList');

    $written = collect(glob("{$directory}/*.json"))->map(fn (string $file): string => (string) file_get_contents($file))->implode("\n");
    array_map(unlink(...), glob("{$directory}/*"));
    rmdir($directory);

    expect($exchanges->matching())->toBe(['POST /sessions', 'GET /projects/7/app-users', 'GET /key/<token>/projects/7/formList'])
        ->and($written)->toContain('Synthetic Device')
        ->and($written)->not->toContain($token)
        ->and($written)->not->toContain(rawurlencode($token))
        ->and($written)->not->toContain('session-token')
        ->and($written)->not->toContain('csrf-value')
        ->and($written)->not->toContain('tester@example.org')
        ->and($written)->not->toContain('central.test');
});
