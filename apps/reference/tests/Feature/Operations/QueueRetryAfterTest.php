<?php

use Stats4sd\OdkLink\Core\Host\HostEnvironment;
use Stats4sd\OdkLink\Core\Host\Precondition;
use Stats4sd\OdkLink\Core\Operations\OperationJob;

use function Pest\Laravel\artisan;

/*
 * An operation job may run for 540 seconds. This app's queue connections keep a job to one worker for
 * longer than that out of the box, so `odk-link:check` has nothing to say about retry_after.
 */

it('reports no retry_after problem on the app\'s queue connections', function (string $connection) {
    artisan('odk-link:install-languages')->assertSuccessful();
    config()->set('queue.default', $connection);

    $codes = array_map(fn (Precondition $problem) => $problem->code, HostEnvironment::problems());

    expect(config("queue.connections.{$connection}.retry_after"))->toBeGreaterThan(OperationJob::timeoutSeconds())
        ->and($codes)->not->toContain('queue.retry_after')
        ->and($codes)->not->toContain('queue.retry_after_unknown')
        ->and($codes)->not->toContain('queue.sync');

    artisan('odk-link:check')
        ->doesntExpectOutputToContain('queue.retry_after')
        ->assertExitCode(0);
})->with(['database', 'redis', 'beanstalkd']);

it('sends operation jobs to the default connection, so that is the one the check reads', function () {
    expect(config('odk-link.operations.connection'))->toBeNull();
});

it('carries the import limits in its published config', function () {
    expect(config('odk-link.import.max_file_kilobytes'))->toBe(10240)
        ->and(config('odk-link.import.max_rows'))->toBe(20000);
});
