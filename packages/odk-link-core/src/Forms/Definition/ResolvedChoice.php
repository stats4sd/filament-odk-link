<?php

namespace Stats4sd\OdkLink\Core\Forms\Definition;

use Stats4sd\OdkLink\Core\Enums\TextField;

final readonly class ResolvedChoice
{
    /**
     * @param  string  $origin  `template` or `owner`.
     * @param  list<array{header: string, value: string}>  $extra
     * @param  array<string, array<string, ResolvedText>>  $texts  Field => language tag => text.
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $filterKey,
        public string $origin,
        public array $extra,
        public array $texts,
    ) {}

    public function text(TextField $field, string $tag): ?ResolvedText
    {
        return $this->texts[$field->value][$tag] ?? null;
    }
}
