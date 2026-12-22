<?php

namespace Stats4sd\OdkLink\Core\Imports\Template;

use Stats4sd\OdkLink\Core\Models\Template;

/** The synchroniser until distribution is built: no action creates a form yet, so there is nothing to bring in line. */
class NullFormModuleSynchroniser implements FormModuleSynchroniser
{
    public function sync(Template $template, ?iterable $forms = null): FormSyncResult
    {
        return new FormSyncResult;
    }
}
