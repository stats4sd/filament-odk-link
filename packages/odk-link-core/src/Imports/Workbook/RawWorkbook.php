<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

/** A workbook as read, before any meaning is given to its columns. */
final readonly class RawWorkbook
{
    /**
     * @param  list<string>  $sheetNames  Every sheet in the file, as named.
     * @param  array<string, RawSheet>  $sheets  The sheets that were read, by name.
     * @param  list<WorkbookIssue>  $issues
     */
    public function __construct(
        public array $sheetNames = [],
        public array $sheets = [],
        public array $issues = [],
    ) {}

    public function sheet(string $name): ?RawSheet
    {
        return $this->sheets[$name] ?? null;
    }

    /** True when the reader found an error: nothing can be said about the content. */
    public function isUnreadable(): bool
    {
        return array_any($this->issues, fn (WorkbookIssue $issue): bool => $issue->isError());
    }
}
