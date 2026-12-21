<?php

namespace Stats4sd\OdkLink\Core\Central;

use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookIssue;

final readonly class WorkbookCheckResult
{
    /**
     * @param  list<WorkbookIssue>  $issues  `central_error` and `central_warning`, source Central. Their text is ODK Central's, already redacted.
     * @param  array{status?: int, code?: string, message?: string}|null  $central  ODK Central's response, for the failure entry of the run.
     */
    public function __construct(
        public WorkbookCheckStatus $status,
        public array $issues = [],
        public ?array $central = null,
    ) {}
}
