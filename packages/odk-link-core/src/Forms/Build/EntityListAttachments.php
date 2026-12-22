<?php

namespace Stats4sd\OdkLink\Core\Forms\Build;

use Stats4sd\OdkLink\Core\Forms\Definition\FormDefinition;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedAttachment;

/**
 * Decides how an attachment that comes from an entity list is delivered with a build: as a file made for the
 * owner, or as a link to a list on ODK Central. Called inside the snapshot transaction: no request, no write.
 */
interface EntityListAttachments
{
    /** Null when the attachment cannot be supplied: the build is then refused with `attachment_source_unavailable`. */
    public function attachmentFor(FormDefinition $definition, ResolvedAttachment $attachment): ?BuildAttachment;
}
