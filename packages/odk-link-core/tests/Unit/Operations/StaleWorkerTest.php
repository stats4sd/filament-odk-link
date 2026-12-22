<?php

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Exceptions\OperationSuperseded;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;
use Stats4sd\OdkLink\Core\Operations\OperationHandle;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Operations\OperationType;

/*
 * L83: an expired worker cannot complete, overwrite or unlock its successor. No second process is needed to
 * show it: the guard is a predicate on a row, so the old handle is simply used after the takeover.
 */

/** A worker that claimed, went quiet past its deadline and was taken over. Returns its handle and the successor's. */
function supersededWorker(Template $template): array
{
    $stale = claimedOperation(OperationType::TemplateImport, $template);

    test()->travel(601)->seconds();

    $successor = operations()->claim(startOperation(OperationType::TemplateImport, $template)->id);

    return [$stale, $successor];
}

it('refuses every guarded call of a superseded worker', function (Closure $call) {
    [$stale] = supersededWorker(Template::factory()->create());

    expect(fn () => $call($stale))->toThrow(fn (OperationSuperseded $superseded) => expect($superseded->operationId)->toBe($stale->operationId));
})->with([
    'checkpoint' => [fn (OperationHandle $handle) => operations()->checkpoint($handle, 'uploading')],
    'increment' => [fn (OperationHandle $handle) => operations()->increment($handle, 'rows')],
    'write' => [fn (OperationHandle $handle) => operations()->write($handle, fn () => 'written')],
    'complete' => [fn (OperationHandle $handle) => operations()->complete($handle)],
]);

it('never runs the callback of a superseded write', function () {
    $template = Template::factory()->create(['title' => 'Newer state']);
    [$stale] = supersededWorker($template);

    try {
        operations()->write($stale, fn () => $template->update(['title' => 'Stale result']));
    } catch (OperationSuperseded) {
        // Expected: the worker stops.
    }

    expect($template->fresh()->title)->toBe('Newer state');
});

it('rolls back the final domain write of a worker superseded before it completes', function () {
    $template = Template::factory()->create(['title' => 'Newer state']);
    [$stale] = supersededWorker($template);

    expect(fn () => DB::transaction(function () use ($stale, $template) {
        $template->update(['title' => 'Stale result']);
        operations()->complete($stale);
    }))->toThrow(OperationSuperseded::class);

    expect($template->fresh()->title)->toBe('Newer state');
});

it('returns false from the fail of a superseded worker and leaves both rows as they were', function () {
    [$stale, $successor] = supersededWorker(Template::factory()->create());
    $before = Operation::query()->orderBy('id')->get()->map->getAttributes()->all();

    expect(operations()->fail($stale, new OperationFailure('unexpected')))->toBeFalse()
        ->and(Operation::query()->orderBy('id')->get()->map->getAttributes()->all())->toBe($before)
        ->and(Operation::query()->findOrFail($successor->operationId)->status)->toBe(OperationStatus::Running)
        ->and(Operation::query()->findOrFail($stale->operationId)->failure_code)->toBe('timed_out');
});

it('lets the successor work and complete while the stale worker is refused', function () {
    [, $successor] = supersededWorker($template = Template::factory()->create());

    operations()->checkpoint($successor, 'parsing');
    operations()->write($successor, function () use ($successor, $template) {
        $template->update(['title' => 'Imported']);
        operations()->complete($successor);
    });

    expect(Operation::query()->findOrFail($successor->operationId)->status)->toBe(OperationStatus::Succeeded)
        ->and($template->fresh()->title)->toBe('Imported');
});

it('fences out the earlier attempt when an expired row is claimed again', function () {
    $operation = startOperation();
    $first = operations()->claim($operation->id);

    $this->travel(601)->seconds();
    $second = operations()->claim($operation->id);

    expect($first->attempt)->toBe(1)
        ->and($second->attempt)->toBe(2)
        ->and(fn () => operations()->checkpoint($first))->toThrow(OperationSuperseded::class)
        ->and(operations()->fail($first, new OperationFailure('unexpected')))->toBeFalse();

    operations()->checkpoint($second, 'resumed');

    expect($operation->fresh()->step)->toBe('resumed');
});

it('returns null from a second claim of a live row and writes nothing', function () {
    $operation = startOperation();
    operations()->claim($operation->id);
    $claimed = $operation->fresh()->getAttributes();

    expect(operations()->claim($operation->id))->toBeNull()
        ->and($operation->fresh()->getAttributes())->toBe($claimed);
});

it('returns null from a claim of a finished or unknown row', function () {
    $handle = claimedOperation();
    operations()->complete($handle);

    expect(operations()->claim($handle->operationId))->toBeNull()
        ->and(operations()->claim(987654))->toBeNull();
});

it('records the claim on the row', function () {
    $this->freezeSecond();
    $operation = startOperation();

    $handle = operations()->claim($operation->id);

    expect($operation->fresh())
        ->status->toBe(OperationStatus::Running)
        ->attempts->toBe(1)
        ->lock_version->toBe(1)
        ->and($handle->attempt)->toBe(1)
        ->and($operation->fresh()->started_at->equalTo(now()))->toBeTrue()
        ->and($operation->fresh()->heartbeat_at->equalTo(now()))->toBeTrue()
        ->and($operation->fresh()->expires_at->equalTo(now()->addSeconds(600)))->toBeTrue();
});

it('accepts a checkpoint that changes nothing within one second', function () {
    $this->freezeSecond();
    $handle = claimedOperation();

    operations()->checkpoint($handle, 'uploading', ['rows' => 3], ['build_id' => 9]);
    operations()->checkpoint($handle, 'uploading', ['rows' => 3], ['build_id' => 9]);
    operations()->checkpoint($handle);

    expect(Operation::query()->findOrFail($handle->operationId))
        ->step->toBe('uploading')
        ->counts->toBe(['rows' => 3])
        ->context->toBe(['build_id' => 9])
        ->lock_version->toBe(4);
});

it('merges counts and context at a checkpoint and keeps the step when none is given', function () {
    $handle = claimedOperation();

    operations()->checkpoint($handle, 'parsing', ['rows' => 3], ['cursor' => 'a', 'build_id' => 9]);
    operations()->checkpoint($handle, counts: ['choices' => 5], context: ['cursor' => 'b']);

    expect(Operation::query()->findOrFail($handle->operationId))
        ->step->toBe('parsing')
        ->counts->toBe(['rows' => 3, 'choices' => 5])
        ->context->toEqualCanonicalizing(['cursor' => 'b', 'build_id' => 9]);
});

it('adds to a counter atomically without reading it', function () {
    $handle = claimedOperation();

    operations()->increment($handle, 'submissions');
    operations()->increment($handle, 'submissions', 4);
    operations()->increment($handle, 'attachments', 2);

    expect(Operation::query()->findOrFail($handle->operationId)->counts)->toEqualCanonicalizing(['submissions' => 5, 'attachments' => 2])
        ->and(fn () => operations()->increment($handle, 'bad".name'))->toThrow(InvalidArgumentException::class);
});

it('merges the final counts when it completes', function () {
    $handle = claimedOperation();
    operations()->increment($handle, 'rows', 10);

    operations()->complete($handle, counts: ['forms_marked' => 2]);

    expect(Operation::query()->findOrFail($handle->operationId)->counts)->toEqualCanonicalizing(['rows' => 10, 'forms_marked' => 2]);
});

it('returns the result of a write the worker still owns', function () {
    $handle = claimedOperation();

    expect(operations()->write($handle, fn () => 'stored'))->toBe('stored');
});

it('lets many jobs share one run until it finishes', function () {
    $this->freezeSecond();
    $operation = startOperation(OperationType::Pull, Form::factory()->create());

    $first = operations()->share($operation->id);
    $second = operations()->share($operation->id);
    operations()->increment($first, 'submissions');
    operations()->increment($second, 'submissions');

    expect($first->attempt)->toBeNull()
        ->and($operation->fresh()->status)->toBe(OperationStatus::Running)
        ->and($operation->fresh()->attempts)->toBe(0)
        ->and($operation->fresh()->counts)->toBe(['submissions' => 2])
        ->and($operation->fresh()->expires_at->equalTo(now()->addSeconds(600)))->toBeTrue();

    operations()->complete($first);

    expect(fn () => operations()->increment($second, 'submissions'))->toThrow(OperationSuperseded::class)
        ->and(fn () => operations()->share($operation->id))->toThrow(OperationSuperseded::class);
});
