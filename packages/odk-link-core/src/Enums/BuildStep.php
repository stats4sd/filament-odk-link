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
}
