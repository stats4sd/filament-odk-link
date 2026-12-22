<?php

namespace Stats4sd\OdkLink\Core\Imports\Template;

use Stats4sd\OdkLink\Core\Models\Template;

/** A synchroniser that leaves every form alone. Not bound by the package: a test binds it to import without touching forms. */
class NullFormModuleSynchroniser implements FormModuleSynchroniser
{
    public function sync(Template $template, ?iterable $forms = null): FormSyncResult
    {
        return new FormSyncResult;
    }
}
