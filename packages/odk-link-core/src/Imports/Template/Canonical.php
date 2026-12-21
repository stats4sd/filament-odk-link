<?php

namespace Stats4sd\OdkLink\Core\Imports\Template;

/**
 * Compares a stored value with an incoming one exactly. PHP's loose comparison would call `'1'` and `'01'`
 * the same; MySQL reorders the keys of a stored JSON object, so key order is ignored and nothing else is.
 */
final class Canonical
{
    public static function same(mixed $stored, mixed $incoming): bool
    {
        return self::normalise($stored) === self::normalise($incoming);
    }

    /** A stored JSON column as an array. A column that is not valid JSON reads as an empty array. */
    public static function decode(mixed $json): array
    {
        if (is_array($json)) {
            return $json;
        }

        $decoded = is_string($json) ? json_decode($json, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    public static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function normalise(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::normalise(...), $value);

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }
}
