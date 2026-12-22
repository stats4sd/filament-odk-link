<?php

use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Stats4sd\OdkLink\Core\Events\OperationFailed;
use Stats4sd\OdkLink\Core\Exceptions\HostNotConfigured;
use Stats4sd\OdkLink\Core\Exceptions\OperationSuperseded;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationHandle;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\TestOperationJob;

/*
 * The worker of one run. It carries ids, claims before it works, re-checks that its subject and owner are
 * still there, and turns anything thrown into a failed run with a safe code.
 */

beforeEach(function () {
    TestOperationJob::reset();
});

function runJob(Operation $operation): TestOperationJob
{
    $job = TestOperationJob::for($operation);

    app()->call([$job, 'handle']);

    return $job;
}

it('claims the run, then does its work with the handle of that claim', function () {
    $operation = startOperation();
    TestOperationJob::$work = fn (OperationHandle $handle) => operations()->write($handle, fn () => operations()->complete($handle, counts: ['rows' => 12]));

    runJob($operation);

    expect(TestOperationJob::$handles)->toHaveCount(1)
        ->and(TestOperationJob::$handles[0]->attempt)->toBe(1)
        ->and($operation->fresh()->status)->toBe(OperationStatus::Succeeded)
        ->and($operation->fresh()->counts)->toBe(['rows' => 12]);
});

it('never retries, fails on timeout, and stops before the run can be taken over', function () {
    config()->set('odk-link.operations.running_timeout', 300);
    config()->set('odk-link.operations.connection', 'redis');
    config()->set('odk-link.operations.queue', 'odk-link');

    $job = TestOperationJob::for(Operation::factory()->create());

    expect($job->tries)->toBe(1)
        ->and($job->failOnTimeout)->toBeTrue()
        ->and($job->timeout)->toBe(270)
        ->and($job->connection)->toBe('redis')
        ->and($job->queue)->toBe('odk-link');
});

it('uses the application\'s default queue when none is configured', function () {
    config()->offsetUnset('odk-link.operations');

    $job = TestOperationJob::for(Operation::factory()->create());

    expect($job->connection)->toBeNull()
        ->and($job->queue)->toBeNull()
        ->and($job->timeout)->toBe(540);
});

it('exits without working or writing when the run was already claimed', function () {
    Log::spy();
    $operation = startOperation();
    operations()->claim($operation->id);
    $claimed = $operation->fresh()->getAttributes();

    runJob($operation);

    expect(TestOperationJob::$handles)->toBe([])
        ->and($operation->fresh()->getAttributes())->toBe($claimed);

    Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context) => $context['operation_id'] === $operation->id)->once();
});

it('exits without working when the run has already finished', function () {
    $operation = startOperation();
    operations()->complete(operations()->claim($operation->id));

    runJob($operation);

    expect(TestOperationJob::$handles)->toBe([])
        ->and($operation->fresh()->status)->toBe(OperationStatus::Succeeded);
});

it('fails the run as subject_missing when its subject is gone', function () {
    $template = Template::factory()->create();
    $operation = startOperation(OperationType::TemplateImport, $template);
    DB::table('odk_templates')->where('id', $template->id)->delete();

    runJob($operation);

    expect(TestOperationJob::$handles)->toBe([])
        ->and($operation->fresh()->status)->toBe(OperationStatus::Failed)
        ->and($operation->fresh()->failure_code)->toBe('subject_missing')
        ->and($operation->fresh()->active_lock)->toBeNull();
});

it('fails the run as owner_inactive when the owner stopped being active after the start', function () {
    $team = Team::factory()->create();
    $operation = startOperation(OperationType::Deploy, Form::factory()->ownedBy($team)->create());
    $team->update(['archived_at' => now()]);

    runJob($operation);

    expect(TestOperationJob::$handles)->toBe([])
        ->and($operation->fresh()->failure_code)->toBe('owner_inactive')
        ->and($operation->fresh()->cause_key)->toBe("odk_form:{$operation->subject_id}:deploy:owner_inactive");
});

it('turns an exception into a failed run with a safe code and a redacted detail', function () {
    Log::spy();
    Event::fake([OperationFailed::class]);
    config()->set('odk-link.odk.password', 'hunter2secret');
    $operation = startOperation();
    TestOperationJob::$work = fn () => throw new LogicException('Central rejected password hunter2secret');

    runJob($operation);

    expect($operation->fresh())
        ->status->toBe(OperationStatus::Failed)
        ->failure_code->toBe('unexpected')
        ->active_lock->toBeNull()
        ->and($operation->fresh()->errors)->toEqual([[
            'code' => 'unexpected',
            'params' => [],
            'central' => null,
            'exception_class' => LogicException::class,
            'detail' => 'Central rejected password [redacted]',
        ]]);

    Event::assertDispatchedTimes(OperationFailed::class, 1);
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => ! str_contains(json_encode($context), 'hunter2secret'))->once();
});

it('rolls back the write that threw and still fails the run', function () {
    $template = Template::factory()->create(['title' => 'Before']);
    $operation = startOperation(OperationType::TemplateImport, $template);
    TestOperationJob::$work = fn (OperationHandle $handle) => operations()->write($handle, function () use ($template) {
        $template->update(['title' => 'Half imported']);

        throw new RuntimeException('Row 14 is invalid.');
    });

    runJob($operation);

    expect($template->fresh()->title)->toBe('Before')
        ->and($operation->fresh()->failure_code)->toBe('unexpected');
});

it('stops quietly when it is superseded and never fails the run', function () {
    Log::spy();
    $operation = startOperation();
    TestOperationJob::$work = fn (OperationHandle $handle) => throw new OperationSuperseded($handle->operationId);

    runJob($operation);

    expect($operation->fresh()->status)->toBe(OperationStatus::Running)
        ->and($operation->fresh()->failure_code)->toBeNull();

    Log::shouldHaveReceived('info')->once();
    Log::shouldNotHaveReceived('error');
});

it('fails the run through failed() when the worker was killed', function () {
    $operation = startOperation();
    $job = TestOperationJob::for($operation);
    operations()->claim($operation->id);

    $job->failed(new TimeoutExceededException(TestOperationJob::class . ' has timed out.'));

    expect($operation->fresh())
        ->status->toBe(OperationStatus::Failed)
        ->failure_code->toBe('timed_out')
        ->active_lock->toBeNull();
});

it('changes nothing through failed() when the run has already finished', function () {
    $operation = startOperation();
    operations()->complete(operations()->claim($operation->id));

    TestOperationJob::for($operation)->failed(new RuntimeException('Late failure.'));

    expect($operation->fresh()->status)->toBe(OperationStatus::Succeeded)
        ->and($operation->fresh()->errors)->toBe([]);
});

it('refuses to work on a host that is not configured, before claiming', function () {
    $operation = startOperation();
    config()->set('odk-link.contracts.authorizer', 'Missing\\Authorizer');

    expect(fn () => runJob($operation))->toThrow(HostNotConfigured::class)
        ->and($operation->fresh()->status)->toBe(OperationStatus::Queued);
});

it('joins a shared run instead of claiming it, so many jobs work under one operation', function () {
    TestOperationJob::$isShared = true;
    TestOperationJob::$work = fn (OperationHandle $handle) => operations()->increment($handle, 'submissions');
    $operation = startOperation(OperationType::Pull, Form::factory()->create());

    runJob($operation);
    runJob($operation);

    expect(TestOperationJob::$handles)->toHaveCount(2)
        ->and(TestOperationJob::$handles[0]->attempt)->toBeNull()
        ->and($operation->fresh()->counts)->toBe(['submissions' => 2])
        ->and($operation->fresh()->status)->toBe(OperationStatus::Running);

    operations()->complete(TestOperationJob::$handles[0]);
    runJob($operation);

    expect(TestOperationJob::$handles)->toHaveCount(2);
});

it('runs through the queue: start, dispatch after commit, claim, work, complete', function () {
    config()->set('queue.default', 'sync');
    TestOperationJob::$work = fn (OperationHandle $handle) => operations()->complete($handle);

    $operation = startOperation(job: TestOperationJob::for(...));

    expect($operation->fresh()->status)->toBe(OperationStatus::Succeeded);
});
