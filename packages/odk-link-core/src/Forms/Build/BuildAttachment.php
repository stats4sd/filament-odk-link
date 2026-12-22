<?php

namespace Stats4sd\OdkLink\Core\Forms\Build;

use Stats4sd\OdkLink\Core\Enums\AttachmentSource;

/** One file a build carries: what it is called, where its bytes come from and what they are. */
final readonly class BuildAttachment
{
    /**
     * @param  string  $sha256  Of the bytes that will be sent.
     * @param  string  $md5  Of the same bytes: what ODK Central reports for a stored file.
     * @param  ?int  $mediaId  For a template's file: the media row the bytes are copied from.
     * @param  ?string  $contents  For a generated file: its bytes, held in memory.
     * @param  ?string  $listName  For a choice-list CSV: the list it is made from.
     */
    public function __construct(
        public string $name,
        public AttachmentSource $source,
        public AttachmentDelivery $delivery,
        public string $sha256,
        public string $md5,
        public int $bytes,
        public ?int $mediaId = null,
        public ?string $contents = null,
        public ?string $listName = null,
    ) {}

    /** A file made now, from its bytes. */
    public static function generated(string $name, AttachmentSource $source, string $contents, ?string $listName = null): self
    {
        return new self(
            name: $name,
            source: $source,
            delivery: AttachmentDelivery::Upload,
            sha256: hash('sha256', $contents),
            md5: md5($contents),
            bytes: strlen($contents),
            contents: $contents,
            listName: $listName,
        );
    }
}
