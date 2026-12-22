<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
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
