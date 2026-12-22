<?php

namespace Stats4sd\OdkLink\Core\Forms;

/**
 * One survey row of content given for an owner's module or replacement.
 *
 * The row that closes a group or repeat is given as an `end group` / `end repeat` row; its name is not
 * needed. The list a select uses and the file a question reads are taken from the type, as in a workbook.
 */
final readonly class ModuleRow
{
    /**
     * @param  string  $type  As in an XLSForm: `text`, `select_one colours`, `begin group`, `end group`, …
     * @param  array<string, ?string>  $columns  Any of the expression columns by name: `relevant`, `constraint`, `calculation`, `required`, `read_only`, `default`, `repeat_count`, `appearance`, `parameters`, `choice_filter`, `trigger`.
     * @param  array<string, string>  $extra  Any other survey column, header => value.
     * @param  array<string, array<string, string>>  $texts  Field (`label`, `hint`, …) => language tag => text.
     */
    public function __construct(
        public string $name,
        public string $type,
        public array $columns = [],
        public array $extra = [],
        public array $texts = [],
    ) {}

    public function with(?string $name = null, ?string $type = null, ?array $columns = null, ?array $extra = null, ?array $texts = null): self
    {
        return new self($name ?? $this->name, $type ?? $this->type, $columns ?? $this->columns, $extra ?? $this->extra, $texts ?? $this->texts);
    }
}
