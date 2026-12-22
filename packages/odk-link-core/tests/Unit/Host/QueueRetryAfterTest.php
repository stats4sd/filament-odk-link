<?php

/*
 * A queue connection whose retry_after is not above the job timeout hands a running operation to a second
 * worker; with one try the queue then fails it and a run that is still working is closed. The check warns.
 */

use Stats4sd\OdkLink\Core\Host\HostEnvironment;
use Stats4sd\OdkLink\Core\Host\Precondition;
use Stats4sd\OdkLink\Core\Host\PreconditionLevel;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Operations\OperationJob;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;
use Stats4sd\OdkLink\Core\Tests\Support\TestOperationJob;

// The environment check also asks ODK Central about the configured account and platform project.
beforeEach(fn () => (new FakeOdkCentral)->hasProject(1)->fake());

/** @return list<array{0: string, 1: string}>  Code and message of each queue problem. */
function queueProblems(): array
{
    $problems = array_filter(HostEnvironment::problems(), fn (Precondition $problem) => str_starts_with($problem->code, 'queue.'));

    foreach ($problems as $problem) {
        expect($problem->level)->toBe(PreconditionLevel::Warning);
    }

    return array_values(array_map(fn (Precondition $problem) => [$problem->code, $problem->message], $problems));
}

function useQueueConnection(string $name, array $settings, ?string $operationsConnection = null): void
{
    config()->set("queue.connections.{$name}", $settings);
    config()->set('queue.default', $operationsConnection === null ? $name : 'sync');
    config()->set('odk-link.operations.connection', $operationsConnection);
}

it('derives the job timeout from the running timeout, in one place', function (mixed $runningTimeout, int $timeout) {
    config()->set('odk-link.operations.running_timeout', $runningTimeout);

    expect(OperationJob::timeoutSeconds())->toBe($timeout)
        ->and((new TestOperationJob(1, 'odk_template', 1, null))->timeout)->toBe($timeout);
})->with([
    'the default' => [600, 540],
    'not set' => [null, 540],
    'short' => [5, 4],
    'one second' => [1, 1],
    'nonsense' => [0, 1],
]);

it('warns when retry_after is below the job timeout', function () {
    useQueueConnection('database', ['driver' => 'database', 'retry_after' => 90]);

    expect(queueProblems())->toBe([[
        'queue.retry_after',
        'The queue connection [database] hands a job to another worker after 90 seconds, but an ODK Link operation may run for 540. Set its retry_after above 540, for example 660.',
    ]]);
});

it('warns when retry_after equals the job timeout', function () {
    useQueueConnection('redis', ['driver' => 'redis', 'retry_after' => 540]);

    expect(array_column(queueProblems(), 0))->toBe(['queue.retry_after']);
});

it('reports nothing when retry_after is above the job timeout', function (int $retryAfter) {
    useQueueConnection('database', ['driver' => 'database', 'retry_after' => $retryAfter]);

    expect(queueProblems())->toBe([]);
})->with([541, 660]);

it('follows a changed running timeout', function () {
    config()->set('odk-link.operations.running_timeout', 1200);
    useQueueConnection('database', ['driver' => 'database', 'retry_after' => 660]);

    expect(queueProblems()[0][1])->toContain('may run for 1080')->toContain('for example 1200.');
});

it('keeps the sync warning for a sync connection and adds nothing', function () {
    useQueueConnection('sync', ['driver' => 'sync']);

    expect(queueProblems())->toBe([['queue.sync', 'The queue connection is sync. Operations will run inside the request.']]);
});

it('says it cannot tell for a connection with no retry_after', function () {
    useQueueConnection('sqs', ['driver' => 'sqs', 'queue' => 'default']);

    expect(queueProblems())->toBe([[
        'queue.retry_after_unknown',
        'The queue connection [sqs] has no retry_after setting, so this check cannot tell when it hands a job to another worker. An ODK Link operation may run for 540 seconds: check by hand that the connection waits longer than that (on SQS, the queue\'s visibility timeout).',
    ]]);
});

it('checks the connection operations are sent to, not the default one', function () {
    config()->set('queue.connections.sync', ['driver' => 'sync']);
    useQueueConnection('operations', ['driver' => 'database', 'retry_after' => 90], operationsConnection: 'operations');

    expect(array_column(queueProblems(), 0))->toBe(['queue.retry_after'])
        ->and(queueProblems()[0][1])->toContain('[operations]');

    config()->set('queue.connections.operations.retry_after', 660);

    expect(queueProblems())->toBe([]);
});

it('exits 0 from odk-link:check with the warning printed', function () {
    Language::factory()->create();
    config()->set('media-library.disk_name', 'local');
    useQueueConnection('database', ['driver' => 'database', 'retry_after' => 90]);

    $this->artisan('odk-link:check')
        ->expectsOutputToContain('[queue.retry_after] The queue connection [database] hands a job to another worker after 90 seconds')
        ->expectsOutputToContain('ODK Link is ready (1 warnings).')
        ->assertExitCode(0);
});
