<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

final readonly class ParsedAttachmentReference
{
    public const string SELECT_FROM_FILE = 'select_from_file';

    public const string EXTERNAL = 'external';

    public const string MEDIA = 'media';

    /**
     * @param  list<string>  $referencedBy  Question names; for a choice, `list_name/name`.
     * @param  string  $kind  The first kind of reference found: `select_from_file`, `external` or `media`.
     */
    public function __construct(
        public string $name,
        public array $referencedBy,
        public string $kind,
    ) {}
}
