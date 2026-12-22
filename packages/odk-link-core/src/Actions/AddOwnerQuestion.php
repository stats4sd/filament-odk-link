<?php

namespace Stats4sd\OdkLink\Core\Actions;

use InvalidArgumentException;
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
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

/**
 * Adds one question to content the owner's users maintain: a replacement started with
 * `CopyModuleForOwner`, or the owner's own module. Groups and repeats are not added one row at a time:
 * structure is changed by giving the module's whole content to `ReplaceModule`.
 */
class AddOwnerQuestion
{
    public function __construct(
        private AccessGate $gate,
        private OwnerContent $content,
        private OwnerModules $modules,
        private ModuleContentStore $store,
    ) {}

    /**
     * @param  ?string  $after  The name of the row the question follows (`__end:{name}` for after a closed group); null puts it last.
     *
     * @throws AccessDenied|OwnerInactive
     * @throws OwnerMismatch the content is not part of this form's template, or is another owner's
     * @throws OwnerContentRefused `not_owner_question`, `host_managed`, `structure_row`, `question_name_taken`, or every fault of the question
     * @throws InvalidArgumentException `$after` names no row of the content
     */
    public function handle(Actor $by, Form $form, ModuleVariant $variant, ModuleRow $question, ?string $after = null): SurveyRow
    {
        $this->gate->authorize($by, Ability::FormsManage, Access::Change, $form);

        return $this->content->change($form, MarkFormsStale::OWNER_QUESTIONS, function (OwnerChange $change) use ($variant, $question, $after): SurveyRow {
            $variant = $this->modules->editable($change, $variant);

            if (OwnerModules::isStructure($question->type)) {
                throw OwnerContentRefused::because(OwnerContentRefused::STRUCTURE_ROW);
            }

            $content = $this->store->read($variant);
            $rows = $content->moduleRows();
            $index = count($rows);

            if ($after !== null) {
                $found = array_search($after, array_column($content->rows, 'name'), true);

                if ($found === false) {
                    throw new InvalidArgumentException('The row to add the question after is not in this content.');
                }

                $index = $found + 1;
            }

            $this->modules->assertNameFreeInForm($change, $variant, $question->name);

            array_splice($rows, $index, 0, [$question]);

            $this->modules->storeRows($change, $variant, new ModuleContent($rows));
            $change->made();

            return SurveyRow::query()->where('module_variant_id', $variant->getKey())->where('name', $question->name)->firstOrFail();
        });
    }
}
