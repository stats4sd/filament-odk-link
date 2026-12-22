<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Forms\ModuleContent;
use Stats4sd\OdkLink\Core\Forms\ModuleContentStore;
use Stats4sd\OdkLink\Core\Forms\OwnerChange;
use Stats4sd\OdkLink\Core\Forms\OwnerContent;
use Stats4sd\OdkLink\Core\Forms\OwnerModules;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

/**
 * Removes one question, with its text, from content the owner's users maintain. The last question of a
 * replacement cannot go: discard the replacement, or leave the module out of the form.
 */
class DeleteOwnerQuestion
{
    public function __construct(
        private AccessGate $gate,
        private OwnerContent $content,
        private OwnerModules $modules,
        private ModuleContentStore $store,
    ) {}

    /**
     * @throws AccessDenied|OwnerInactive
     * @throws OwnerMismatch the question is not part of this form's template, or is another owner's
     * @throws OwnerContentRefused `not_owner_question`, `host_managed`, `structure_row` or `replacement_empty`
     */
    public function handle(Actor $by, Form $form, SurveyRow $row): void
    {
        $this->gate->authorize($by, Ability::FormsManage, Access::Change, $form);

        $this->content->change($form, MarkFormsStale::OWNER_QUESTIONS, function (OwnerChange $change) use ($row): void {
            $row = $this->modules->editableQuestion($change, $row);
            $content = $this->store->read($row->variant);
            $rows = $content->moduleRows();

            array_splice($rows, (int) array_search((string) $row->name, array_column($content->rows, 'name'), true), 1);

            $this->modules->storeRows($change, $row->variant, new ModuleContent($rows));
            $change->made();
        });
    }
}
