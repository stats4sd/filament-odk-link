<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

use Stats4sd\OdkLink\Core\Enums\TextField;

/** One non-blank text cell: which field, in which language. */
final readonly class ParsedText
{
    public function __construct(
        public TextField $field,
        public string $languageTag,
        public string $text,
    ) {}
}
