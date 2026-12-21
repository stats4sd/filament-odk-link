<?php

namespace Stats4sd\OdkLink\Core\Support;

/** What a pull did to one submission, as handed to the host's SubmissionProcessor. */
final readonly class SubmissionChange
{
    public function __construct(
        public int $formId,
        public int $ownerId,
        public string $centralId,
        public ?int $submissionId,
        public int $revision,
        public SubmissionOutcome $outcome,
    ) {}
}
