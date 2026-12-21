<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

/** One data row that has at least one value. */
final readonly class RawRow
{
    /**
     * @param  array<int, string>  $cells  Column index (A is 1) => normalised value. Blank cells are absent.
     * @param  list<int>  $formulas  The columns whose cell holds a formula; its text is the value.
     */
    public function __construct(
        public int $number,
        public array $cells,
        public array $formulas = [],
    ) {}
}
