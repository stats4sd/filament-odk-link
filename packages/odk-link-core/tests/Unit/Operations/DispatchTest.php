<?php

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Stats4sd\OdkLink\Core\Events\OperationFailed;
use Stats4sd\OdkLink\Core\Exceptions\OperationDispatchFailed;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Tests\Support\TestOperationJob;

/*
 * L83: the job is dispatched after commit, and a dispatch that fails leaves a terminal, unlocked row, so the
 * caller can start again. The suite's wrapping transaction is the baseline, so `afterCommit` callbacks run
 * when the application's own transaction commits.
 */

beforeEach(function () {
    TestOperationJob::reset();
});

/** Swaps in a bus that cannot dispatch and returns the real one, to put back. */
function throwingDispatcher(string $message): Dispatcher
{
    $real = app(Dispatcher::class);
    $dispatcher = Mockery::mock(Dispatcher::class);
    $dispatcher->shouldReceive('dispatch')->andThrow(new RuntimeException($message));

    app()->instance(Dispatcher::class, $dispatcher);

    return $real;
}

it('pushes the job, carrying identity only, once the start has committed', function () {
    Queue::fake();

    $operation = startOperation(job: TestOperationJob::for(...));

    Queue::assertPushed(fn (TestOperationJob $job) => $job->operationId === $operation->id
        && $job->subjectType === 'odk_template'
        && $job->subjectId === $operation->subject_id
        && $job->ownerId === null);
    Queue::assertCount(1);
});

it('pushes nothing inside a caller\'s open transaction, and pushes at its commit', function () {
    Queue::fake();

    DB::transaction(function () {
        startOperation(job: TestOperationJob::for(...));

        Queue::assertNothingPushed();
    });

    Queue::assertPushed(TestOperationJob::class, 1);
});

it('leaves no row and no job when the caller rolls back', function () {
    Queue::fake();
    $template = Template::factory()->create();

    try {
        DB::transaction(function () use ($template) {
            startOperation(OperationType::TemplateImport, $template, job: TestOperationJob::for(...));

            throw new RuntimeException('The caller changed its mind.');
        });
    } catch (RuntimeException) {
        // The caller's own failure.
    }

    Queue::assertNothingPushed();
    expect(Operation::query()->count())->toBe(0);
});

it('dispatches no job when none is given', function () {
    Queue::fake();

    startOperation();

    Queue::assertNothingPushed();
});

it('closes the run as dispatch_failed and unlocked when the dispatcher throws, so a second start succeeds', function () {
    Event::fake([OperationFailed::class]);
    Log::spy();
    $realDispatcher = throwingDispatcher('Connection refused [tcp://redis.internal:6379] password=hunter2secret');
    config()->set('odk-link.odk.password', 'hunter2secret');
    $template = Template::factory()->create();

    expect(fn () => startOperation(OperationType::TemplateImport, $template, job: TestOperationJob::for(...)))
        ->toThrow(function (OperationDispatchFailed $failure) {
            expect($failure->getMessage())->toBe('The work could not be queued. Nothing was changed. Please try again.')
                ->and(Operation::query()->findOrFail($failure->operationId)->status)->toBe(OperationStatus::Failed);
        });

    $failed = Operation::query()->sole();

    expect($failed->failure_code)->toBe('dispatch_failed')
        ->and($failed->active_lock)->toBeNull()
        ->and($failed->finished_at)->not->toBeNull()
        ->and($failed->errors[0]['exception_class'])->toBe(RuntimeException::class)
        ->and($failed->errors[0]['detail'])->toBe('Connection refused [tcp://redis.internal:6379] password=[redacted]');

    Event::assertDispatched(fn (OperationFailed $event) => $event->operationId === $failed->id && $event->failureCode === 'dispatch_failed');
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context) => ! str_contains(json_encode($context), 'hunter2secret'))->once();

    app()->instance(Dispatcher::class, $realDispatcher);
    Queue::fake();

    expect(startOperation(OperationType::TemplateImport, $template, job: TestOperationJob::for(...))->status)->toBe(OperationStatus::Queued);
    Queue::assertPushed(TestOperationJob::class, 1);
});

it('reports a failed dispatch at the caller\'s commit, with the caller\'s other writes kept', function () {
    throwingDispatcher('The queue is down.');
    $template = Template::factory()->create(['title' => 'Before']);

    expect(fn () => DB::transaction(function () use ($template) {
        $template->update(['title' => 'After']);
        startOperation(OperationType::TemplateImport, $template, job: TestOperationJob::for(...));
    }))->toThrow(OperationDispatchFailed::class);

    expect($template->fresh()->title)->toBe('After')
        ->and(Operation::query()->sole()->failure_code)->toBe('dispatch_failed');
});
