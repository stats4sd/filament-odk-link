<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookIssue;

/**
 * The workbook passed every check that needs no database and was then refused against the stored content.
 * Thrown inside the import's transaction, which rolls back. The issues say why; the message names none.
 */
class ImportRefused extends RuntimeException
{
    /** @param  list<WorkbookIssue>  $issues  Every issue found while applying, the refusing errors included. */
    public function __construct(public readonly array $issues)
    {
        parent::__construct('The workbook was refused while it was being applied.');
    }

    /** @param  list<WorkbookIssue>  $issues */
    public static function because(array $issues): self
    {
        return new self($issues);
    }
}
