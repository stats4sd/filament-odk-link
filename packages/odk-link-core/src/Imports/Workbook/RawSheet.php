<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

/** One sheet as read: the headers of row 1 and every later row that holds a value. */
final readonly class RawSheet
{
    /**
     * @param  list<RawHeader>  $headers  In column order. A blank header cell is absent.
     * @param  list<RawRow>  $rows  In row order.
     */
    public function __construct(
        public string $name,
        public array $headers,
        public array $rows,
    ) {}
}
