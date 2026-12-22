<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookIssue;

/** A workbook uploaded to replace a module has errors. Nothing was changed. */
class InvalidModuleWorkbook extends RuntimeException
{
    /** @param  list<WorkbookIssue>  $issues  Every issue of the workbook, warnings included. */
    public function __construct(public readonly array $issues)
    {
        parent::__construct((string) __('odk-link::forms.module_workbook_invalid'));
    }
}
