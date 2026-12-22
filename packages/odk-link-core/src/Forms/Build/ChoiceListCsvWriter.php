<?php

namespace Stats4sd\OdkLink\Core\Forms\Build;

use Stats4sd\OdkLink\Core\Contracts\ChoiceListCsv;

/**
 * The only serialiser of a CSV attachment: UTF-8 without a byte-order mark, `\n` line ends, a field quoted
 * only when it needs it. The same table always gives the same bytes, and so the same hash.
 */
class ChoiceListCsvWriter
{
    /** A `name` heading, every heading once and not blank, every cell a string, every row as wide as the headings. */
    public function accepts(ChoiceListCsv $table): bool
    {
        $headers = $table->headers;

        if (! array_is_list($headers) || ! in_array('name', $headers, true) || count(array_unique($headers)) !== count($headers)) {
            return false;
        }

        if (array_any($headers, fn (mixed $header): bool => ! is_string($header) || trim($header) === '')) {
            return false;
        }

        if (! array_is_list($table->rows)) {
            return false;
        }

        return array_all(
            $table->rows,
            fn (mixed $row): bool => is_array($row) && array_is_list($row) && count($row) === count($headers) && array_all($row, fn (mixed $cell): bool => is_string($cell)),
        );
    }

    /** The bytes of a table that `accepts()` has passed. */
    public function bytes(ChoiceListCsv $table): string
    {
        $lines = array_map(
            fn (array $row): string => implode(',', array_map(fn (mixed $value): string => self::field((string) $value), $row)),
            [$table->headers, ...$table->rows],
        );

        return implode("\n", $lines) . "\n";
    }

    private static function field(string $value): string
    {
        if ($value !== trim($value) || strpbrk($value, ",\"\r\n") !== false) {
            return '"' . str_replace('"', '""', $value) . '"';
        }

        return $value;
    }
}
