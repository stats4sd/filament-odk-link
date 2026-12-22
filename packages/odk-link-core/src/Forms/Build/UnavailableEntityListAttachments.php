<?php

namespace Stats4sd\OdkLink\Core\Forms\Build;

use Stats4sd\OdkLink\Core\Forms\Definition\FormDefinition;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedAttachment;

/** Entity lists are not delivered yet: a form that refers to one cannot be built, and says why. */
class UnavailableEntityListAttachments implements EntityListAttachments
{
    public function attachmentFor(FormDefinition $definition, ResolvedAttachment $attachment): ?BuildAttachment
    {
        return null;
    }
}
