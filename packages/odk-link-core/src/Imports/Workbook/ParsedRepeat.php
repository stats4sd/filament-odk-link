<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

/** A repeat by its own full path (`/crop_rep/plot_rep`), which is ODK Central's field path. */
final readonly class ParsedRepeat
{
    public function __construct(
        public string $path,
        public string $name,
        public string $moduleKey,
        public ?string $label,
    ) {}
}
