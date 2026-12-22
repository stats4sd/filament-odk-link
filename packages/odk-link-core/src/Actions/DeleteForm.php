<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpact;
use Stats4sd\OdkLink\Core\Deletion\OwnerTemplateContent;
use Stats4sd\OdkLink\Core\Deletion\StoredMedia;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\DeletionRefused;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Models\Form;

/**
 * Deletes a form that has no submissions, with its builds, module selection, app-user assignments, finished
 * operations and stored files. An owner has one form per template (D3), so the owner's content under that
 * template goes with it: the owner's modules, variants, lists, choices, hidden choices, text and mappings.
 *
 * The ability is `forms.deploy` at owner scope: deleting a form changes the owner's form structure.
 *
 * Local only. C6 inserts the ODK Central step after the local checks and before the local delete (P17).
 */
class DeleteForm
{
    public function __construct(private AccessGate $gate) {}

    /**
     * @return DeletionImpact What was removed.
     *
     * @throws AccessDenied|OwnerInactive when the gate refuses the actor
     * @throws DeletionRefused when a blocker remains; nothing is removed
     */
    public function handle(Actor $by, Form $form): DeletionImpact
    {
        $this->gate->authorize($by, Ability::FormsDeploy, Access::Change, $form);

        $database = $form->getConnection();

        return $database->transaction(function () use ($form, $database): DeletionImpact {
            // A submission being stored waits on this lock and then fails on its foreign key.
            $database->table('odk_forms')->where('id', $form->getKey())->lockForUpdate()->first(['id']);

            $impact = $form->deletionImpact();

            if (! $impact->canDelete()) {
                throw DeletionRefused::because($impact);
            }

            $content = OwnerTemplateContent::of($form);

            // The draft and published builds are referenced by the form itself.
            $database->table('odk_forms')->where('id', $form->getKey())->update(['draft_build_id' => null, 'published_build_id' => null]);

            StoredMedia::remove($content->media(), $database);

            // Children first: each statement only removes rows nothing left still references.
            $content->texts()->delete();
            $content->hiddenChoices()->delete();
            $content->formModules()->delete();
            $content->appUserForms()->delete();
            $content->surveyRows()->delete();
            $content->variants()->delete();
            $content->modules()->delete();
            $content->choices()->delete();
            $content->choiceLists()->delete();
            $content->dataMappings()->delete();
            $content->builds()->delete();
            $content->operations()->delete();

            $form->delete();

            return $impact;
        });
    }
}
