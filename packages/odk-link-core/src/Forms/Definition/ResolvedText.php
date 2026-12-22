<?php

namespace Stats4sd\OdkLink\Core\Forms\Definition;

/** The text a form shows for one field of an item in one language, and where it came from. */
final readonly class ResolvedText
{
    public const string TEMPLATE = 'template';

    public const string OWNER = 'owner';

    /**
     * @param  string  $origin  `template` or `owner`.
     * @param  bool  $stale  The owner wrote it against a source text that has since changed. It is still used.
     */
    public function __construct(
        public string $text,
        public string $origin,
        public bool $stale = false,
    ) {}

    public function isBlank(): bool
    {
        return trim($this->text) === '';
    }
}
