<?php

namespace Stats4sd\OdkLink\Core\Contracts;

/**
 * The table of one CSV attachment: its headings and its rows. A table, not bytes, so the package is the only
 * writer of the file and the same table always gives the same bytes.
 */
final readonly class ChoiceListCsv
{
    /**
     * What a host returns is checked before it is written, so the types say only what is certain. A table
     * that is not as described here refuses the build with `choice_list_csv_invalid`.
     *
     * @param  array<mixed>  $headers  A list of strings: each once, none blank, one of them `name`.
     * @param  array<mixed>  $rows  A list of rows, each a list of strings as wide as the headers.
     */
    public function __construct(
        public array $headers,
        public array $rows,
    ) {}
}
