<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

/** The issues of one run, collected before anything is reported. */
final class IssueBag
{
    private const array SHEET_ORDER = ['survey' => 1, 'choices' => 2, 'settings' => 3, 'entities' => 4];

    /** @var list<WorkbookIssue> */
    private array $issues = [];

    /** @param  iterable<WorkbookIssue>  $issues */
    public function __construct(iterable $issues = [])
    {
        foreach ($issues as $issue) {
            $this->add($issue);
        }
    }

    public function add(WorkbookIssue $issue): static
    {
        $this->issues[] = $issue;

        return $this;
    }

    /** @param  IssueBag|iterable<WorkbookIssue>  $issues */
    public function merge(IssueBag | iterable $issues): static
    {
        foreach ($issues instanceof IssueBag ? $issues->issues : $issues as $issue) {
            $this->add($issue);
        }

        return $this;
    }

    /** @return list<WorkbookIssue> */
    public function errors(): array
    {
        return array_values(array_filter($this->all(), fn (WorkbookIssue $issue): bool => $issue->isError()));
    }

    /** @return list<WorkbookIssue> */
    public function warnings(): array
    {
        return array_values(array_filter($this->all(), fn (WorkbookIssue $issue): bool => ! $issue->isError()));
    }

    public function hasErrors(): bool
    {
        return array_any($this->issues, fn (WorkbookIssue $issue): bool => $issue->isError());
    }

    public function isEmpty(): bool
    {
        return $this->issues === [];
    }

    public function has(IssueCode $code, ?string $sheet = null): bool
    {
        return array_any(
            $this->issues,
            fn (WorkbookIssue $issue): bool => $issue->code === $code->value && ($sheet === null || $issue->sheet === $sheet),
        );
    }

    /**
     * The codes, sorted and without repeats.
     *
     * @return list<string>
     */
    public function codes(?IssueSeverity $severity = null): array
    {
        $codes = [];

        foreach ($this->issues as $issue) {
            if ($severity === null || $issue->severity === $severity) {
                $codes[$issue->code] = true;
            }
        }

        $codes = array_keys($codes);
        sort($codes);

        return $codes;
    }

    /**
     * Every issue in sheet, row, code order. An issue of the whole file comes first.
     *
     * @return list<WorkbookIssue>
     */
    public function all(): array
    {
        $issues = $this->issues;

        usort($issues, fn (WorkbookIssue $a, WorkbookIssue $b): int => [self::sheetRank($a), $a->row ?? 0, $a->code] <=> [self::sheetRank($b), $b->row ?? 0, $b->code]);

        return $issues;
    }

    private static function sheetRank(WorkbookIssue $issue): int
    {
        if ($issue->sheet === null) {
            return 0;
        }

        return self::SHEET_ORDER[$issue->sheet] ?? 5;
    }
}
