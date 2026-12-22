<?php

namespace Stats4sd\OdkLink\Core\Forms\Definition;

use Stats4sd\OdkLink\Core\Enums\AttachmentSource;

/** A file the form's questions or media refer to by name, and where it would come from. */
final readonly class ResolvedAttachment
{
    /**
     * @param  ?AttachmentSource  $source  Null when the template defines no attachment of that name.
     * @param  ?int  $attachmentId  The template's definition.
     * @param  ?int  $listId  For a choice list source: its key in `FormDefinition::$lists`, null when the list is gone.
     * @param  bool  $available  A stored file, or a choice list that resolves. An entity list is never available here: its delivery is decided at build (`Forms\Build\AttachmentCollector`).
     * @param  list<string>  $referencedBy  Question names.
     */
    public function __construct(
        public string $name,
        public ?AttachmentSource $source,
        public ?int $attachmentId,
        public ?int $listId,
        public ?string $entityListName,
        public bool $available,
        public array $referencedBy,
    ) {}
}
