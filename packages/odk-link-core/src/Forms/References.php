<?php

namespace Stats4sd\OdkLink\Core\Forms;

/** The `${question}` references of an XLSForm expression or text. */
final class References
{
    /** @return list<string> The names referred to, each once, in order of first appearance. */
    public static function in(?string $expression): array
    {
        if ($expression === null || preg_match_all('/\$\{\s*([^}\s]+)\s*\}/u', $expression, $matches) < 1) {
            return [];
        }

        return array_values(array_unique($matches[1]));
    }
}
