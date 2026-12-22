<?php

namespace Stats4sd\OdkLink\Core\Forms\Definition;

final readonly class ResolvedLanguage
{
    public function __construct(
        public int $id,
        public string $tag,
        public string $name,
    ) {}
}
