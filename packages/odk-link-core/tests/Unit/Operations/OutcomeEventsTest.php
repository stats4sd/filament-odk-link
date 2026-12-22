<?php

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Stats4sd\OdkLink\Core\Events\OperationFailed;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\TestOperationCompleted;

/*
 * Outcome events are emitted after commit: a listener never sees a result that can still roll back, and a
 * rollback emits nothing.
 */

beforeEach(function () {
    Event::fake([OperationFailed::class, TestOperationCompleted::class]);
});

it('dispatches the caller\'s success event only once the completing transaction has committed', function () {
    $handle = claimedOperation();

    operations()->write($handle, function () use ($handle) {
        operations()->complete($handle, new TestOperationCompleted($handle->operationId));

        Event::assertNotDispatched(TestOperationCompleted::class);
    });

    Event::assertDispatched(fn (TestOperationCompleted $event) => $event->operationId === $handle->operationId);
    Event::assertDispatchedTimes(TestOperationCompleted::class, 1);
});

it('dispatches no success event when the completing transaction rolls back', function () {
    $handle = claimedOperation();

    try {
        operations()->write($handle, function () use ($handle) {
            operations()->complete($handle, new TestOperationCompleted($handle->operationId));

            throw new RuntimeException('The final domain write failed.');
        });
    } catch (RuntimeException) {
        // The worker's own failure.
    }

    Event::assertNotDispatched(TestOperationCompleted::class);
});

it('dispatches the success event at once when no transaction is open', function () {
    $handle = claimedOperation();

    operations()->complete($handle, new TestOperationCompleted($handle->operationId));

    Event::assertDispatchedTimes(TestOperationCompleted::class, 1);
});

it('dispatches no event when completing with none', function () {
    operations()->complete(claimedOperation());

    Event::assertNothingDispatched();
});

it('dispatches OperationFailed after commit, carrying ids and scalars', function () {
    $requester = User::create(['name' => 'Requester']);
    $form = Form::factory()->create();
    $handle = operations()->claim(Operation::factory()->forSubject($form, OperationType::Deploy)->create(['requested_by' => $requester->id])->id);

    DB::transaction(function () use ($handle) {
        operations()->fail($handle, new OperationFailure('unexpected'));

        Event::assertNotDispatched(OperationFailed::class);
    });

    Event::assertDispatched(function (OperationFailed $event) use ($handle, $form, $requester) {
        expect($event)->toBeInstanceOf(ShouldDispatchAfterCommit::class)
            ->and(get_object_vars($event))->toBe([
                'operationId' => $handle->operationId,
                'type' => 'deploy',
                'subjectType' => 'odk_form',
                'subjectId' => $form->id,
                'ownerId' => $form->owner_id,
                'failureCode' => 'unexpected',
                'requestedBy' => $requester->id,
            ]);

        return true;
    });
});

it('dispatches no OperationFailed when the failing transaction rolls back', function () {
    $handle = claimedOperation();

    try {
        DB::transaction(function () use ($handle) {
            operations()->fail($handle, new OperationFailure('unexpected'));

            throw new RuntimeException('Rolled back.');
        });
    } catch (RuntimeException) {
        // Expected.
    }

    Event::assertNotDispatched(OperationFailed::class);
    expect(operations()->claim($handle->operationId))->toBeNull()
        ->and(Operation::query()->findOrFail($handle->operationId)->active_lock)->not->toBeNull();
});

it('dispatches one OperationFailed per failed run and none for a refused fail', function () {
    $handle = claimedOperation();

    operations()->fail($handle, new OperationFailure('unexpected'));
    operations()->fail($handle, new OperationFailure('unexpected'));
    operations()->abandon($handle->operationId, new RuntimeException('Killed.'));

    Event::assertDispatchedTimes(OperationFailed::class, 1);
});
