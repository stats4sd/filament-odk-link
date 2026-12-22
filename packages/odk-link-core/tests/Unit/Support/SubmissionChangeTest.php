<?php

use Stats4sd\OdkLink\Core\Contracts\SubmissionProcessor;
use Stats4sd\OdkLink\Core\Support\NullSubmissionProcessor;
use Stats4sd\OdkLink\Core\Support\SubmissionChange;
use Stats4sd\OdkLink\Core\Support\SubmissionOutcome;

it('carries the identifiers of a changed submission and cannot be altered', function () {
    $change = new SubmissionChange(
        formId: 3,
        ownerId: 5,
        centralId: 'uuid:hh-1',
        submissionId: 11,
        revision: 2,
        outcome: SubmissionOutcome::Revised,
    );

    expect($change->formId)->toBe(3)
        ->and($change->ownerId)->toBe(5)
        ->and($change->centralId)->toBe('uuid:hh-1')
        ->and($change->submissionId)->toBe(11)
        ->and($change->revision)->toBe(2)
        ->and($change->outcome)->toBe(SubmissionOutcome::Revised);
    expect(fn () => $change->revision = 3)->toThrow(Error::class, 'readonly');
});

it('has no local submission once the submission was removed', function () {
    $change = new SubmissionChange(3, 5, 'uuid:hh-1', null, 2, SubmissionOutcome::Removed);

    expect($change->submissionId)->toBeNull();
});

it('names the three outcomes a host processor can receive', function () {
    expect(array_column(SubmissionOutcome::cases(), 'name'))->toBe(['New', 'Revised', 'Removed']);
});

it('hands a submission change to the configured processor', function () {
    $processor = Mockery::spy(NullSubmissionProcessor::class)->makePartial();
    app()->instance(NullSubmissionProcessor::class, $processor);
    $change = new SubmissionChange(3, 5, 'uuid:hh-1', 11, 1, SubmissionOutcome::New);

    app(SubmissionProcessor::class)->process($change);

    $processor->shouldHaveReceived('process')->once()->with($change);
});
