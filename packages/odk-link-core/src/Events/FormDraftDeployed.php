<?php

namespace Stats4sd\OdkLink\Core\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * A deploy finished: ODK Central's draft of the form is the build named, and the form points at it.
 * Dispatched after the transaction that moved the pointer commits. Never dispatched by a publish, and never
 * by a run that failed or lost its claim.
 */
final readonly class FormDraftDeployed implements ShouldDispatchAfterCommit
{
    /**
     * @param  bool  $changed  False when the form's draft was already this build: nothing new was made.
     * @param  int  $warnings  The warnings of the form's validation, kept on the operation.
     */
    public function __construct(
        public int $formId,
        public int $ownerId,
        public int $buildId,
        public int $buildNumber,
        public int $operationId,
        public ?int $requestedBy,
        public bool $changed,
        public int $warnings,
    ) {}
}
