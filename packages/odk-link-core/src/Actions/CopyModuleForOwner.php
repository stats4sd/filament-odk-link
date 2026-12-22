<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\ManagedBy;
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
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

/**
 * Starts an owner's replacement of a template module as a copy of the template's content, text included,
 * for the owner's users to edit. The module keeps its place in the form.
 */
class CopyModuleForOwner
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
     * @throws OwnerContentRefused `module_not_replaceable` or `replacement_exists`
     */
    public function handle(Actor $by, Form $form, Module $module, ManagedBy $managedBy = ManagedBy::Team): ModuleVariant
    {
        $this->gate->authorize($by, Ability::FormsManage, Access::Change, $form);

        return $this->content->change($form, MarkFormsStale::MODULE_REPLACEMENT, function (OwnerChange $change) use ($module, $managedBy): ModuleVariant {
            $module = $this->modules->replaceable($change, $module);

            if ($this->modules->ownerVariant($change, $module) !== null) {
                throw OwnerContentRefused::because(OwnerContentRefused::REPLACEMENT_EXISTS);
            }

            $base = $this->modules->templateVariant($module) ?? throw OwnerContentRefused::because(OwnerContentRefused::MODULE_NOT_REPLACEABLE);

            $this->modules->replace($change, $module, $this->store->read($base), $managedBy);

            event(new ModuleReplacementChanged((int) $change->form->getKey(), (int) $module->getKey(), $change->ownerId(), OwnerModules::CREATED));

            return $this->modules->writtenVariant($change, $module);
        });
    }
}
