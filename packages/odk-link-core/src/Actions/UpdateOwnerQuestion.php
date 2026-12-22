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
use Stats4sd\OdkLink\Core\Forms\ModuleRow;
use Stats4sd\OdkLink\Core\Forms\OwnerChange;
use Stats4sd\OdkLink\Core\Forms\OwnerContent;
use Stats4sd\OdkLink\Core\Forms\OwnerModules;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

/**
 * Changes one question of content the owner's users maintain: its name, type, expressions and text, all as
 * given. The question keeps its place. What it already is writes nothing and marks nothing.
 */
class UpdateOwnerQuestion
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
     * @throws OwnerContentRefused `not_owner_question`, `host_managed`, `structure_row`, `question_name_taken`, or every fault of the question
     */
    public function handle(Actor $by, Form $form, SurveyRow $row, ModuleRow $question): SurveyRow
    {
        $this->gate->authorize($by, Ability::FormsManage, Access::Change, $form);

        return $this->content->change($form, MarkFormsStale::OWNER_QUESTIONS, function (OwnerChange $change) use ($row, $question): SurveyRow {
            $row = $this->modules->editableQuestion($change, $row);
            $variant = $row->variant;

            if (OwnerModules::isStructure($question->type)) {
                throw OwnerContentRefused::because(OwnerContentRefused::STRUCTURE_ROW);
            }

            $content = $this->store->read($variant);
            $rows = $content->moduleRows();
            $index = array_search((string) $row->name, array_column($content->rows, 'name'), true);

            if ($question->name !== $row->name) {
                $this->modules->assertNameFreeInForm($change, $variant, $question->name);
            }

            $rows[$index] = $question;

            if ($this->modules->storeRows($change, $variant, new ModuleContent($rows), [(string) $row->name => $question->name], [$question->name])) {
                $change->made();
            }

            return $row->refresh();
        });
    }
}
