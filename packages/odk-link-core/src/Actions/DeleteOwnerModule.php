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
use Stats4sd\OdkLink\Core\Forms\ModuleContentStore;
use Stats4sd\OdkLink\Core\Forms\OwnerChange;
use Stats4sd\OdkLink\Core\Forms\OwnerContent;
use Stats4sd\OdkLink\Core\Forms\OwnerModules;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormModule;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

/**
 * Removes an owner's own module from its form for good: its questions and their text, its content, its
 * place in the form and the module. Answers already collected are not touched.
 */
class DeleteOwnerModule
{
    public function __construct(
        private AccessGate $gate,
        private OwnerContent $content,
        private OwnerModules $modules,
        private ModuleContentStore $store,
    ) {}

    /**
     * @throws AccessDenied|OwnerInactive
     * @throws OwnerMismatch the module is not part of this form's template, or is another owner's
     * @throws OwnerContentRefused `not_owner_module`
     */
    public function handle(Actor $by, Form $form, Module $module): void
    {
        $this->gate->authorize($by, Ability::FormsManage, Access::Change, $form);

        $this->content->change($form, MarkFormsStale::MODULE_SELECTION, function (OwnerChange $change) use ($module): void {
            $module = $this->modules->own($change, $module);
            $variantIds = ModuleVariant::query()->where('module_id', $module->getKey())->pluck('id');

            $this->store->remove(SurveyRow::query()->whereIn('module_variant_id', $variantIds)->get()->all());

            ModuleVariant::query()->whereKey($variantIds)->delete();
            FormModule::query()->where('module_id', $module->getKey())->delete();
            $module->delete();

            $change->made();
        });
    }
}
