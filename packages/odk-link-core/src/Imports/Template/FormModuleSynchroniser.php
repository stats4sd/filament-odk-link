<?php

namespace Stats4sd\OdkLink\Core\Imports\Template;

use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Template;

/**
 * Gives every form of a template a selection row for each template module it lacks.
 *
 * The import calls it inside its transaction, after the content and the default data structures are written
 * and before the revision becomes current, holding the exclusive template lock. An implementation writes
 * only `odk_form_modules` (and, through the stale marker, `odk_forms`), makes no remote call and starts no
 * operation. A form whose owner is inactive or gone is skipped, never an error.
 *
 * Bound to `DatabaseFormModuleSynchroniser`. Any other caller (`Actions\SyncFormWithTemplate`, and the deploy
 * from C6) calls it inside its own transaction, holding the template's shared lock and the form's row.
 */
interface FormModuleSynchroniser
{
    /** @param  iterable<Form>|null  $forms  Null: every form of the template. */
    public function sync(Template $template, ?iterable $forms = null): FormSyncResult;
}
