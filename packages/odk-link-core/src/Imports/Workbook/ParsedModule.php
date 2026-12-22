<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

final readonly class ParsedModule
{
    public string $contentHash;

    /**
     * @param  string  $key  The module key. `''` holds the rows whose module cell is blank, which the validator refuses.
     * @param  int  $position  1-based, in order of first appearance.
     * @param  list<ParsedSurveyRow>  $rows  In position order.
     */
    public function __construct(
        public string $key,
        public int $position,
        public array $rows,
    ) {
        $this->contentHash = self::hash($rows);
    }

    /**
     * SHA-256 of the canonical JSON of the rows. Computed from the workbook, never from stored values.
     *
     * @param  list<ParsedSurveyRow>  $rows
     */
    public static function hash(array $rows): string
    {
        $canonical = json_encode(
            array_map(fn (ParsedSurveyRow $row): array => $row->hashable(), $rows),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        return hash('sha256', $canonical);
    }
}
