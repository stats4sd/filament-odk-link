<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

/**
 * One thing found in a workbook: a stable code, where it is, and the values its sentence needs.
 *
 * The parameters hold text typed by the workbook's author (and, for a Central issue, text from ODK
 * Central). The message is plain text: whatever renders it as HTML must escape it.
 */
final readonly class WorkbookIssue
{
    /** @param  array<string, scalar|list<scalar>|null>  $params */
    public function __construct(
        public string $code,
        public IssueSeverity $severity,
        public IssueSource $source = IssueSource::Local,
        public ?string $sheet = null,
        public ?int $row = null,
        public ?string $column = null,
        public array $params = [],
    ) {}

    public function isError(): bool
    {
        return $this->severity === IssueSeverity::Error;
    }

    /** The translated sentence. A code with no sentence of its own gets the general one. */
    public function message(): string
    {
        $key = "odk-link::import.issues.{$this->code}";
        $replacements = $this->replacements();
        $message = __($key, $replacements);

        return is_string($message) && $message !== $key
            ? $message
            : (string) __('odk-link::import.issues.unknown', $replacements);
    }

    /** @return array{code: string, severity: string, source: string, sheet: ?string, row: ?int, column: ?string, params: array<string, mixed>} */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'severity' => $this->severity->value,
            'source' => $this->source->value,
            'sheet' => $this->sheet,
            'row' => $this->row,
            'column' => $this->column,
            'params' => $this->params,
        ];
    }

    /** @param  array<string, mixed>  $issue  The shape toArray() gives. An unknown severity is read as an error. */
    public static function fromArray(array $issue): self
    {
        return new self(
            code: (string) ($issue['code'] ?? 'unknown'),
            severity: IssueSeverity::tryFrom((string) ($issue['severity'] ?? '')) ?? IssueSeverity::Error,
            source: IssueSource::tryFrom((string) ($issue['source'] ?? '')) ?? IssueSource::Local,
            sheet: isset($issue['sheet']) ? (string) $issue['sheet'] : null,
            row: isset($issue['row']) ? (int) $issue['row'] : null,
            column: isset($issue['column']) ? (string) $issue['column'] : null,
            params: is_array($issue['params'] ?? null) ? $issue['params'] : [],
        );
    }

    /**
     * The parameters as text, a list joined with commas, with the place of the issue beside them.
     *
     * @return array<string, string>
     */
    private function replacements(): array
    {
        $replacements = [];

        foreach (['sheet' => $this->sheet, 'row' => $this->row, 'column' => $this->column, ...$this->params] as $name => $value) {
            $replacements[$name] = match (true) {
                is_array($value) => implode(', ', array_map(self::text(...), $value)),
                default => self::text($value),
            };
        }

        return $replacements;
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            $value === null => '–',
            is_bool($value) => $value ? 'yes' : 'no',
            is_scalar($value) => (string) $value,
            default => '',
        };
    }
}
