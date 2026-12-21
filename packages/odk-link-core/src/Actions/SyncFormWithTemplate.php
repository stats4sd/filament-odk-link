<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Imports\Template\FormModuleSynchroniser;
use Stats4sd\OdkLink\Core\Imports\Template\FormSyncResult;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Support\TemplateLock;

/**
 * Gives one form a selection for each current template module it lacks, each immediately after its template
 * predecessor. Nothing the owner chose is changed: no selection is removed, re-included or reordered.
 *
 * An import does this for every active owner's form in its own transaction. This is for the form it passed
 * over because its owner was inactive at the time, and for the deploy (C6) to call before it builds. Running
 * it on a form that is in line changes nothing. A form that gains a module is marked as possibly out of date.
 *
 * The ability is `forms.deploy` at the owner's scope, as for `DeleteForm`: it changes the owner's form structure.
 */
class SyncFormWithTemplate
{
    public function __construct(
        private AccessGate $gate,
        private TemplateLock $lock,
        private FormModuleSynchroniser $forms,
        private MarkFormsStale $stale,
    ) {}

    /** @throws AccessDenied|OwnerInactive */
    public function handle(Actor $by, Form $form): FormSyncResult
    {
        $this->gate->authorize($by, Ability::FormsDeploy, Access::Change, $form);

        $database = $form->getConnection();

        return $database->transaction(function () use ($form, $database): FormSyncResult {
            $template = $form->template()->firstOrFail();

            // Shared with other owners' changes and exclusive of an import, which changes the modules. Then the
            // form itself, so two requests for one form cannot both add the same module.
            $this->lock->shared($template);
            $database->table('odk_forms')->where('id', $form->getKey())->lockForUpdate()->first(['id']);

            $result = $this->forms->sync($template, [$form]);
            $this->stale->forForms($result->gained, MarkFormsStale::TEMPLATE_IMPORT);

            return $result;
        });
    }
}
