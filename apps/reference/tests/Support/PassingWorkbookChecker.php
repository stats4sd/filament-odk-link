<?php

namespace Tests\Support;

use Stats4sd\OdkLink\Core\Central\WorkbookChecker;
use Stats4sd\OdkLink\Core\Central\WorkbookCheckResult;
use Stats4sd\OdkLink\Core\Central\WorkbookCheckStatus;
use Stats4sd\OdkLink\Core\Models\Template;

/**
 * Stands in for ODK Central's check of a workbook, and passes it. This suite runs with `ODK_URL` unset, and
 * an import whose workbook ODK Central did not check fails: a test that needs an imported template binds this
 * with `PassingWorkbookChecker::install()`. What the shipped checker does is proved in the core package.
 */
class PassingWorkbookChecker implements WorkbookChecker
{
    /** @var list<int> The id of each template checked, in order. */
    public array $checked = [];

    public static function install(): self
    {
        $checker = new self;
        app()->instance(WorkbookChecker::class, $checker);

        return $checker;
    }

    public function check(Template $template, string $workbookPath): WorkbookCheckResult
    {
        $this->checked[] = (int) $template->getKey();

        return new WorkbookCheckResult(WorkbookCheckStatus::Passed);
    }
}
