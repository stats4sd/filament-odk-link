<?php

use Illuminate\Support\Facades\Event;
use Stats4sd\OdkLink\Core\Events\OperationFailed;
use Stats4sd\OdkLink\Core\Exceptions\OperationAlreadyRunning;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Tests\Models\User;

/*
 * L83: a run whose worker or dispatch was lost ends as failed, `timed_out`, and releases its lock, either
 * when the next start takes over or when the sweeper closes it. Time is the application clock, so the tests
 * travel instead of waiting.
 */

beforeEach(function () {
    Event::fake([OperationFailed::class]);
});

dataset('abandoned runs', [
    'a queued run nobody picked up' => [fn (Template $template) => startOperation(OperationType::TemplateImport, $template)->id, 901],
    'a running run whose worker died' => [fn (Template $template) => claimedOperation(OperationType::TemplateImport, $template)->operationId, 601],
]);

it('lets a new start take over an expired run and closes the old one as timed out', function (Closure $abandon, int $secondsLater) {
    $this->freezeSecond();
    $template = Template::factory()->create();
    $abandonedId = $abandon($template);

    $this->travel($secondsLater)->seconds();
    $successor = startOperation(OperationType::TemplateImport, $template);

    $abandoned = Operation::query()->findOrFail($abandonedId);

    expect($successor->status)->toBe(OperationStatus::Queued)
        ->and($successor->id)->not->toBe($abandonedId)
        ->and($abandoned->status)->toBe(OperationStatus::Failed)
        ->and($abandoned->failure_code)->toBe('timed_out')
        ->and($abandoned->cause_key)->toBe("odk_template:{$template->id}:template_import:timed_out")
        ->and($abandoned->errors)->toHaveCount(1)
        ->and($abandoned->errors[0]['code'])->toBe('timed_out')
        ->and($abandoned->active_lock)->toBeNull()
        ->and($abandoned->finished_at->equalTo(now()))->toBeTrue();

    Event::assertDispatchedTimes(OperationFailed::class, 1);
    Event::assertDispatched(fn (OperationFailed $event) => $event->operationId === $abandonedId
        && $event->failureCode === 'timed_out'
        && $event->type === 'template_import'
        && $event->subjectType === 'odk_template'
        && $event->subjectId === $template->id);
})->with('abandoned runs');

it('does not take over a run that is still inside its deadline', function (Closure $abandon, int $secondsLater) {
    $template = Template::factory()->create();
    $liveId = $abandon($template);

    $this->travel($secondsLater - 2)->seconds();

    expect(fn () => startOperation(OperationType::TemplateImport, $template))->toThrow(OperationAlreadyRunning::class)
        ->and(Operation::query()->findOrFail($liveId)->active_lock)->not->toBeNull();

    Event::assertNotDispatched(OperationFailed::class);
})->with('abandoned runs');

it('closes an expired run from the sweeper with no new start', function (Closure $abandon, int $secondsLater) {
    $template = Template::factory()->create();
    $abandonedId = $abandon($template);

    $this->travel($secondsLater)->seconds();
    $stillLive = startOperation();

    expect(operations()->closeExpired())->toBe(1);

    expect(Operation::query()->findOrFail($abandonedId))
        ->status->toBe(OperationStatus::Failed)
        ->failure_code->toBe('timed_out')
        ->active_lock->toBeNull()
        ->and(Operation::query()->findOrFail($stillLive->id)->status)->toBe(OperationStatus::Queued)
        ->and(operations()->closeExpired())->toBe(0);

    Event::assertDispatchedTimes(OperationFailed::class, 1);
})->with('abandoned runs');

it('closes a queued run whose process died between commit and dispatch', function () {
    $requester = User::create(['name' => 'Requester']);
    $lost = Operation::factory()->queued()->create(['requested_by' => $requester->id, 'expires_at' => now()->addMinutes(15)]);

    $this->travel(16)->minutes();

    expect(operations()->closeExpired())->toBe(1)
        ->and($lost->fresh()->status)->toBe(OperationStatus::Failed);

    Event::assertDispatched(fn (OperationFailed $event) => $event->operationId === $lost->id && $event->requestedBy === $requester->id);
});

it('extends the deadline of a running run at each checkpoint', function () {
    $this->freezeSecond();
    $handle = claimedOperation();

    $this->travel(590)->seconds();
    operations()->checkpoint($handle, 'parsing');
    $this->travel(590)->seconds();

    expect(operations()->closeExpired())->toBe(0)
        ->and(Operation::query()->findOrFail($handle->operationId)->expires_at->equalTo(now()->addSeconds(10)))->toBeTrue();
});
