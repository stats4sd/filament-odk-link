<?php

namespace Stats4sd\OdkLink\Core\Support;

use InvalidArgumentException;

/** The canonical spelling of a language tag: language lower case, script title case, region upper case. */
final class LanguageTag
{
    public static function canonical(string $tag): string
    {
        $tag = str_replace('_', '-', trim($tag));

        if (preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{1,8})*$/', $tag) !== 1) {
            throw new InvalidArgumentException("[{$tag}] is not a language tag. Use a form such as fr or fr-SN.");
        }

        $subtags = explode('-', $tag);
        $canonical = [strtolower(array_shift($subtags))];

        foreach ($subtags as $subtag) {
            $canonical[] = match (true) {
                strlen($subtag) === 4 && ctype_alpha($subtag) => ucfirst(strtolower($subtag)),
                strlen($subtag) === 2 || (strlen($subtag) === 3 && ctype_digit($subtag)) => strtoupper($subtag),
                default => strtolower($subtag),
            };
        }

        return implode('-', $canonical);
    }
}
