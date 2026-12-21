<?php

namespace Stats4sd\OdkLink\Core\Imports\Template;

use Stats4sd\OdkLink\Core\Actions\InspectTemplateWorkbook;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueBag;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedWorkbook;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookParser;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookReader;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookValidator;
use Stats4sd\OdkLink\Core\Models\Language;

/** Reads, parses and validates a stored workbook for the import job, with the limits and languages of this installation. */
class WorkbookLoader
{
    /** @return array{0: ParsedWorkbook, 1: IssueBag} The workbook, and every issue the local checks found. */
    public function load(string $path): array
    {
        $workbook = (new WorkbookParser)->parse(
            (new WorkbookReader(InspectTemplateWorkbook::maxRows()))->read($path),
            Language::query()->pluck('tag')->all(),
        );

        return [$workbook, (new IssueBag)->merge($workbook->issues)->merge((new WorkbookValidator)->validate($workbook))];
    }
}
