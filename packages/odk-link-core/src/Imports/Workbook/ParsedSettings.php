<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

final readonly class ParsedSettings
{
    /**
     * @param  array<string, string>  $values  Every non-blank cell of row 2. Known keys under their lower-case name, any other under its header as typed.
     * @param  ?string  $defaultLanguageTag  Resolved from `default_language`; null when blank, absent or not usable.
     */
    public function __construct(
        public bool $sheetPresent,
        public array $values = [],
        public ?string $defaultLanguageTag = null,
        public ?string $instanceName = null,
    ) {}
}
