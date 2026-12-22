<?php

/*
 * C5 design, section 8: `odk-link:check` asks ODK Central two things when it is configured. One sign-in with
 * the configured account (`central.sign_in`, a warning: ODK Central may only be down) and one read of the
 * configured platform project (`central.platform_project`, an error: the setting is wrong).
 */

use Illuminate\Support\Sleep;
use Stats4sd\OdkLink\Core\Central\CentralConnection;
use Stats4sd\OdkLink\Core\Central\CentralSessions;
use Stats4sd\OdkLink\Core\Host\HostConfiguration;
use Stats4sd\OdkLink\Core\Host\HostEnvironment;
use Stats4sd\OdkLink\Core\Host\Precondition;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

/** @return list<array{string, string, string}> code, level and message of each problem about ODK Central */
function centralProblemsOfCheck(): array
{
    $problems = array_filter(HostEnvironment::problems(), fn (Precondition $problem) => str_starts_with($problem->code, 'central.'));

    return array_values(array_map(fn (Precondition $problem) => [$problem->code, $problem->level->value, $problem->message], $problems));
}

beforeEach(function () {
    $this->central = (new FakeOdkCentral)->hasProject(1)->fake();
});

it('reports nothing when the account signs in and the configured platform project is there', function () {
    expect(centralProblemsOfCheck())->toBe([])
        ->and($this->central->requests())->toBe(['POST /sessions', 'GET /projects/1']);
});

it('signs in with the configured account each time, never trusting a cached session', function () {
    app(CentralSessions::class)->token(CentralConnection::required());
    $this->central->acceptOnly('platform@odk.test', 'a password that was changed');

    expect(centralProblemsOfCheck())->toBe([
        ['central.sign_in', 'warning', 'ODK Central could not be used with the platform\'s account (central_authentication_failed). Template checks, deploys and pulls will fail until it can.'],
    ]);
});

it('warns, and does not fail the check, when ODK Central cannot be reached', function () {
    Sleep::fake();
    $this->central->timeOutNext('POST', '/sessions', 3);

    expect(centralProblemsOfCheck())->toBe([
        ['central.sign_in', 'warning', 'ODK Central could not be used with the platform\'s account (central_unreachable). Template checks, deploys and pulls will fail until it can.'],
    ]);
});

it('reports a configured platform project that ODK Central does not have as an error', function () {
    config()->set('odk-link.odk.platform_project_id', 44);

    expect(centralProblemsOfCheck())->toBe([
        ['central.platform_project', 'error', 'ODK_PLATFORM_PROJECT_ID is 44, and the platform\'s account finds no such project on ODK Central. Set it to a project that exists, or remove it to have one created.'],
    ]);
});

it('reads no project when none is configured', function () {
    config()->set('odk-link.odk.platform_project_id', null);

    expect(centralProblemsOfCheck())->toBe([])
        ->and($this->central->requests())->toBe(['POST /sessions']);
});

it('asks ODK Central nothing when it is not configured, and says what is missing', function (string $key, string $code) {
    config()->set("odk-link.odk.{$key}", null);

    expect(array_column(centralProblemsOfCheck(), 0))->toBe([$code])
        ->and($this->central->requests())->toBe([]);
})->with([
    ['url', 'central.url'],
    ['username', 'central.credentials'],
    ['password', 'central.credentials'],
]);

it('asks ODK Central nothing outside the check: not when the provider boots, not when a job validates the host', function () {
    HostConfiguration::assertValid();

    expect($this->central->requests())->toBe([]);
});

it('fails odk-link:check for a platform project that is missing, and passes it with a warning when the sign-in fails', function () {
    Language::factory()->create();
    config()->set('odk-link.odk.platform_project_id', 44);

    $this->artisan('odk-link:check')->expectsOutputToContain('central.platform_project')->assertFailed();

    config()->set('odk-link.odk.platform_project_id', null);
    $this->central->acceptOnly('platform@odk.test', 'a password that was changed');

    $this->artisan('odk-link:check')->expectsOutputToContain('central.sign_in')->assertSuccessful();
});
