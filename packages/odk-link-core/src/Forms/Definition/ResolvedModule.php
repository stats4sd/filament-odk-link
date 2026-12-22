<?php

namespace Stats4sd\OdkLink\Core\Forms\Definition;

use Stats4sd\OdkLink\Core\Enums\ManagedBy;

/** One included module of a form, with the content that stands for it. */
final readonly class ResolvedModule
{
    public const string TEMPLATE = 'template';

    public const string REPLACEMENT = 'replacement';

    public const string OWN = 'own';

    /**
     * @param  string  $source  `template`, `replacement` (the owner's content for a template module) or `own` (the owner's module).
     * @param  bool  $baseChanged  For a replacement: the template's content has changed since it was made or last confirmed.
     */
    public function __construct(
        public int $moduleId,
        public string $key,
        public string $label,
        public int $variantId,
        public string $source,
        public ?ManagedBy $managedBy,
        public bool $baseChanged,
        public ?string $contentHash,
    ) {}
}
