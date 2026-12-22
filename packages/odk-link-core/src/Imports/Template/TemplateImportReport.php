<?php

namespace Stats4sd\OdkLink\Core\Imports\Template;

use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookIssue;

/** What one import did to the stored content: its counters and the issues only the database could show. */
final class TemplateImportReport
{
    /** Counters of content written or removed. Any of them above zero means the template changed. */
    private const array CONTENT_COUNTERS = [
        'modules_created', 'modules_updated', 'modules_removed', 'modules_retired',
        'rows_created', 'rows_updated', 'rows_removed', 'rows_retired',
        'lists_created', 'lists_updated', 'lists_removed', 'lists_retired',
        'choices_created', 'choices_updated', 'choices_removed', 'choices_retired',
        'texts_created', 'texts_updated', 'texts_removed',
        'attachments_created', 'attachments_removed',
        'tables_created', 'tables_removed', 'mappings_created', 'mappings_removed',
        'variables_created', 'variables_updated', 'variables_retired',
    ];

    /** Counters of what the import did to forms. They follow a change; they are not one. */
    private const array FORM_COUNTERS = ['forms_synced', 'forms_marked', 'forms_skipped_inactive'];

    /** @var array<string, int> */
    private array $counts = [];

    /** @var list<WorkbookIssue> */
    private array $issues = [];

    private bool $settingsChanged = false;

    public function __construct()
    {
        $this->counts = array_fill_keys([...self::CONTENT_COUNTERS, ...self::FORM_COUNTERS], 0);
    }

    public function count(string $counter, int $by = 1): void
    {
        $this->counts[$counter] += $by;
    }

    public function add(WorkbookIssue $issue): void
    {
        $this->issues[] = $issue;
    }

    public function settingsChanged(): void
    {
        $this->settingsChanged = true;
    }

    /** @return list<WorkbookIssue> */
    public function issues(): array
    {
        return $this->issues;
    }

    public function hasErrors(): bool
    {
        return array_any($this->issues, fn (WorkbookIssue $issue): bool => $issue->isError());
    }

    /** True when the import wrote or removed any content, or changed the template's settings. */
    public function changed(): bool
    {
        if ($this->settingsChanged) {
            return true;
        }

        return array_any(self::CONTENT_COUNTERS, fn (string $counter): bool => $this->counts[$counter] > 0);
    }

    /**
     * The counters stored on the operation.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        return [
            ...$this->counts,
            'errors' => count(array_filter($this->issues, fn (WorkbookIssue $issue): bool => $issue->isError())),
            'warnings' => count(array_filter($this->issues, fn (WorkbookIssue $issue): bool => ! $issue->isError())),
        ];
    }
}
