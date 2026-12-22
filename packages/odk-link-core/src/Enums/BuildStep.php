<?php

namespace Stats4sd\OdkLink\Core\Enums;

enum BuildStep: string
{
    case Built = 'built';
    case Uploaded = 'uploaded';
    case AttachmentsDone = 'attachments_done';
    case SchemaRead = 'schema_read';
    case Published = 'published';
    case AccessGranted = 'access_granted';
    case DraftRestored = 'draft_restored';

    /** The steps are reached in the order of the cases: a build never goes back. */
    public function isBefore(self $other): bool
    {
        return array_search($this, self::cases(), true) < array_search($other, self::cases(), true);
    }
}
