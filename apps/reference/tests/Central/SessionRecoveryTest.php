<?php

use Stats4sd\OdkLink\Core\Central\AppUsersEndpoint;
use Stats4sd\OdkLink\Core\Central\CentralConnection;
use Stats4sd\OdkLink\Core\Central\CentralSessions;
use Stats4sd\OdkLink\Core\Central\ProjectsEndpoint;

/*
 * Runbook step 20 (P20): the platform's session is ended on ODK Central while the platform still holds its
 * token. A token is never handed to an expectation here, so a failure cannot print one.
 */

it('signs in again once, and answers, when ODK Central has dropped the platform\'s session', function () {
    $project = $this->central->createDisposableProject();
    $connection = CentralConnection::required();
    $sessions = app(CentralSessions::class);
    app(ProjectsEndpoint::class)->find($project['id']);
    $dropped = $sessions->token($connection);
    $this->central->dropSession($dropped);

    $found = null;
    $sent = $this->exchanges->during(function () use (&$found, $project): void {
        $found = app(ProjectsEndpoint::class)->find($project['id']);
    });

    expect($found?->name)->toBe($project['name'])
        ->and($sent)->toBe(["GET /projects/{$project['id']}", 'POST /sessions', "GET /projects/{$project['id']}"])
        ->and(hash_equals($dropped, $sessions->token($connection)))->toBeFalse();
});

it('repeats a write after signing in again, because the refused one did nothing', function () {
    $project = $this->central->createDisposableProject();
    $connection = CentralConnection::required();
    $this->central->dropSession(app(CentralSessions::class)->token($connection));

    $sent = $this->exchanges->during(fn () => app(AppUsersEndpoint::class)->create($project['id'], 'Synthetic Enumerator'));

    expect($sent)->toBe(["POST /projects/{$project['id']}/app-users", 'POST /sessions', "POST /projects/{$project['id']}/app-users"])
        ->and(array_column($this->central->appUsers($project['id']), 'displayName'))->toBe(['Synthetic Enumerator']);
});
