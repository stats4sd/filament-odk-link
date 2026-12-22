<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

final readonly class ParsedChoice
{
    /**
     * @param  string  $name  `''` when the cell is blank.
     * @param  string  $filterKey  `''` when the list has no filter field or every filter cell is blank.
     * @param  int  $position  1-based within the list, in workbook order.
     * @param  list<array{header: string, value: string}>  $extra
     * @param  list<ParsedText>  $texts
     */
    public function __construct(
        public int $sheetRow,
        public string $name,
        public string $filterKey,
        public int $position,
        public array $extra,
        public array $texts,
    ) {}
}
