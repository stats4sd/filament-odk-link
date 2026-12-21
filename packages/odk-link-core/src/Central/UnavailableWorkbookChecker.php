<?php

namespace Stats4sd\OdkLink\Core\Central;

use Stats4sd\OdkLink\Core\Models\Template;

/**
 * The checker until C5 binds the real one on the rebuilt ODK Central client. It makes no request and says
 * that nothing checked the workbook, so the import records that on the run.
 */
class UnavailableWorkbookChecker implements WorkbookChecker
{
    public function check(Template $template, string $workbookPath): WorkbookCheckResult
    {
        return new WorkbookCheckResult(WorkbookCheckStatus::NotConfigured);
    }
}
