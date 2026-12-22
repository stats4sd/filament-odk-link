<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

/** A language the workbook writes text in. `header` is the language as typed, `French - Senegal (fr-SN)`. */
final readonly class WorkbookLanguage
{
    public function __construct(
        public string $header,
        public string $tag,
        public string $name,
    ) {}
}
