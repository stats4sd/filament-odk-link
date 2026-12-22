<?php

/*
 * C5 design, section 3.1: one ODK Central server and one account. Nothing is sent to a server that is not
 * fully configured, and nothing kept for one server or account is found under another's key.
 */

use Illuminate\Support\Facades\Http;
use Stats4sd\OdkLink\Core\Central\CentralClient;
use Stats4sd\OdkLink\Core\Central\CentralConnection;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;

it('has no connection while the URL, the username or the password is blank', function (string $key, mixed $value) {
    config()->set("odk-link.odk.{$key}", $value);

    expect(CentralConnection::fromConfig())->toBeNull();
})->with([
    'no URL' => ['url', null],
    'a blank URL' => ['url', '  '],
    'a URL that is only the API suffix' => ['url', '/v1/'],
    'no username' => ['username', null],
    'a blank username' => ['username', ' '],
    'no password' => ['password', null],
    'an empty password' => ['password', ''],
]);

it('refuses with the precondition the check prints, and sends nothing', function (string $key, string $code, string $message) {
    Http::fake();
    config()->set("odk-link.odk.{$key}", null);

    expect(fn () => CentralConnection::required())
        ->toThrow(function (MissingPrecondition $missing) use ($code, $message) {
            expect($missing->preconditionCode())->toBe($code)
                ->and($missing->getMessage())->toBe($message);
        })
        ->and(fn () => app(CentralClient::class))->toThrow(MissingPrecondition::class);

    Http::assertNothingSent();
})->with([
    'no URL' => ['url', 'central.url', 'ODK_URL is not set. Template checks, deploys and pulls will be refused until it is.'],
    'no username' => ['username', 'central.credentials', 'ODK_USERNAME or ODK_PASSWORD is not set. Template checks, deploys and pulls will be refused until both are.'],
    'no password' => ['password', 'central.credentials', 'ODK_USERNAME or ODK_PASSWORD is not set. Template checks, deploys and pulls will be refused until both are.'],
]);

it('reads the server address without a trailing slash or the API suffix', function (string $configured) {
    config()->set('odk-link.odk.url', $configured);

    $connection = CentralConnection::required();

    expect($connection->url)->toBe('https://odk.test')
        ->and($connection->baseUrl())->toBe('https://odk.test/v1')
        ->and($connection->host())->toBe('odk.test');
})->with(['https://odk.test', 'https://odk.test/', 'https://odk.test/v1', 'https://odk.test/v1/', ' https://odk.test/V1 ']);

it('has a different key for another server and for another account, and the same key whatever the letter case', function () {
    $connection = new CentralConnection('https://odk.test', 'platform@odk.test', 'secret');

    expect($connection->key())
        ->toBe((new CentralConnection('https://ODK.test', 'Platform@odk.test', 'another password'))->key())
        ->not->toBe((new CentralConnection('https://other.test', 'platform@odk.test', 'secret'))->key())
        ->not->toBe((new CentralConnection('https://odk.test', 'someone@odk.test', 'secret'))->key())
        ->not->toContain('odk.test', 'platform');
});
