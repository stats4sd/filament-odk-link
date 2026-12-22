<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Events\ModuleReplacementChanged;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Forms\ModuleContentStore;
use Stats4sd\OdkLink\Core\Forms\OwnerChange;
use Stats4sd\OdkLink\Core\Forms\OwnerContent;
use Stats4sd\OdkLink\Core\Forms\OwnerModules;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

/**
 * Removes an owner's replacement of a template module, with its rows and their text. The form then takes
 * the template's content for the module again. With no replacement, nothing is written.
 */
class DiscardReplacement
{
    public function __construct(
        private AccessGate $gate,
        private OwnerContent $content,
        private OwnerModules $modules,
        private ModuleContentStore $store,
    ) {}

    /**
     * @throws AccessDenied|OwnerInactive
     * @throws OwnerMismatch the module is not part of this form's template
     * @throws OwnerContentRefused `no_replacement` for an owner's own module, which has nothing to fall back to
     */
    public function handle(Actor $by, Form $form, Module $module): void
    {
        $this->gate->authorize($by, Ability::FormsManage, Access::Change, $form);

        $this->content->change($form, MarkFormsStale::MODULE_REPLACEMENT, function (OwnerChange $change) use ($module): void {
            $module = $change->module($module);

            if ($module->owner_id !== null) {
                throw OwnerContentRefused::because(OwnerContentRefused::NO_REPLACEMENT);
            }

            $variant = $this->modules->ownerVariant($change, $module);

            if ($variant === null) {
                return;
            }

            $this->store->remove(SurveyRow::query()->where('module_variant_id', $variant->getKey())->get()->all());
            $variant->delete();
            $change->made();

            event(new ModuleReplacementChanged((int) $change->form->getKey(), (int) $module->getKey(), $change->ownerId(), OwnerModules::DISCARDED));
        });
    }
}
