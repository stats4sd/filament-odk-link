<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

/** One header cell of row 1. `original` is the text as typed, trimmed; `matched` is its lower-case form. */
final readonly class RawHeader
{
    public function __construct(
        public int $column,
        public string $letter,
        public string $original,
        public string $matched,
    ) {}
}
