<?php

namespace Stats4sd\OdkLink\Core\Central;

use Stats4sd\OdkLink\Core\Models\Template;

interface WorkbookChecker
{
    /**
     * Asks ODK Central to convert the workbook, on a test copy in the platform's own project that no team
     * draft and no earlier revision shares. Leaves nothing behind that the platform reads later.
     *
     * Never throws for a Central or transport failure: that is a result. Never called inside a transaction.
     */
    public function check(Template $template, string $workbookPath): WorkbookCheckResult;
}
