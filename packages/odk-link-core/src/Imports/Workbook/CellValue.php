<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

use PhpOffice\PhpSpreadsheet\RichText\RichText;
use Stringable;

/** The only place a workbook cell becomes a value. Blank is null; `'0'` is a value. */
final class CellValue
{
    public static function normalise(mixed $value): ?string
    {
        $text = match (true) {
            $value === null => '',
            is_string($value) => $value,
            is_bool($value) => $value ? 'TRUE' : 'FALSE',
            is_int($value) => (string) $value,
            is_float($value) => self::fromFloat($value),
            $value instanceof RichText => $value->getPlainText(),
            $value instanceof Stringable => (string) $value,
            default => '',
        };

        $text = self::trim($text);

        return $text === '' ? null : $text;
    }

    /** Outer whitespace removed, the no-break space included. Inner content is untouched. */
    public static function trim(string $text): string
    {
        return preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $text) ?? trim($text);
    }

    /** A whole number as its integer string, anything else as PHP's shortest round-trip string. */
    private static function fromFloat(float $value): string
    {
        if (is_finite($value) && floor($value) === $value && abs($value) < 1e15) {
            return sprintf('%.0F', $value);
        }

        return (string) json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR);
    }
}
