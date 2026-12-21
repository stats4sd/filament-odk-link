<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

final readonly class ParsedChoiceList
{
    /**
     * @param  string  $listName  `''` holds the rows whose list cell is blank, which the validator refuses.
     * @param  list<string>  $extraFields  Headers as typed of the other columns that have a value on a choice of this list.
     * @param  list<string>  $filterFields  The extra fields that are cascade filters.
     * @param  list<ParsedChoice>  $choices
     * @param  bool  $used  A survey row names the list.
     */
    public function __construct(
        public string $listName,
        public array $extraFields,
        public array $filterFields,
        public array $choices,
        public bool $used,
    ) {}
}
