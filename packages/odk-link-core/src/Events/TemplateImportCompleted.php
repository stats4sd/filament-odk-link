<?php

namespace Stats4sd\OdkLink\Core\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * A template import succeeded and its revision is now the template's current one. Dispatched after the
 * transaction that applied the content commits.
 */
final readonly class TemplateImportCompleted implements ShouldDispatchAfterCommit
{
    /**
     * @param  bool  $changed  False when the workbook held what the template already had.
     * @param  bool  $centralChecked  False when ODK Central did not check this workbook.
     */
    public function __construct(
        public int $templateId,
        public int $revisionId,
        public int $revisionNumber,
        public int $operationId,
        public ?int $ownerId,
        public ?int $requestedBy,
        public bool $changed,
        public bool $centralChecked,
        public int $warnings,
    ) {}
}
