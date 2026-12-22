<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookIssue;

/** What the local checks say about a workbook. Nothing was stored to produce it. */
final readonly class WorkbookInspection
{
    /**
     * @param  bool  $importable  No error was found. Warnings do not stop an import.
     * @param  list<WorkbookIssue>  $issues  In sheet, row, code order.
     * @param  string  $checksum  SHA-256 of the bytes.
     * @param  array{modules: list<string>, languages: list<string>, questions: int, choice_lists: int, choices: int, repeats: list<string>, attachments: list<string>, default_language: ?string}  $summary
     */
    public function __construct(
        public bool $importable,
        public array $issues,
        public string $checksum,
        public array $summary,
    ) {}
}
