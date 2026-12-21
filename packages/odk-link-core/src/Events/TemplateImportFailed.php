<?php

namespace Stats4sd\OdkLink\Core\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * A template import ended as failed, however it failed: in its job, at dispatch, by timing out. The template
 * is as it was before the upload. `failureCode` is a key of `odk-link::operations.failures`.
 */
final readonly class TemplateImportFailed implements ShouldDispatchAfterCommit
{
    public function __construct(
        public int $templateId,
        public ?int $revisionId,
        public int $operationId,
        public string $failureCode,
        public ?int $requestedBy,
    ) {}
}
