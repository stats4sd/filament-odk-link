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
use Stats4sd\OdkLink\Core\Forms\ModuleContent;
use Stats4sd\OdkLink\Core\Forms\OwnerChange;
use Stats4sd\OdkLink\Core\Forms\OwnerContent;
use Stats4sd\OdkLink\Core\Forms\OwnerModules;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

/**
 * Gives an owner its own content for a module: a replacement of a template module that allows it, or new
 * content for the owner's own module. The content is taken whole. A row whose name it keeps stays the same
 * row; the others are added or removed with their text.
 *
 * Content with a fault is refused with every fault and nothing is changed. Content the owner already has
 * writes nothing, marks nothing and announces nothing.
 */
class ReplaceModule
{
    public function __construct(
        private AccessGate $gate,
        private OwnerContent $content,
        private OwnerModules $modules,
    ) {}

    /**
     * @throws AccessDenied|OwnerInactive
     * @throws OwnerMismatch the module is not part of this form's template, or is another owner's
     * @throws OwnerContentRefused `module_not_replaceable`, or every fault of the content (`problems`)
     */
    public function handle(Actor $by, Form $form, Module $module, ModuleContent $content, ManagedBy $managedBy = ManagedBy::Host): ModuleVariant
    {
        $this->gate->authorize($by, Ability::FormsManage, Access::Change, $form);

        return $this->content->change($form, MarkFormsStale::MODULE_REPLACEMENT, function (OwnerChange $change) use ($module, $content, $managedBy): ModuleVariant {
            $module = $change->module($module);

            if ($module->owner_id !== null) {
                $variant = $this->modules->writtenVariant($change, $this->modules->own($change, $module));

                if ($this->modules->storeRows($change, $variant, $content)) {
                    $change->made();
                }

                return $variant;
            }

            $module = $this->modules->replaceable($change, $module);
            $outcome = $this->modules->replace($change, $module, $content, $managedBy);

            if ($outcome !== OwnerModules::UNCHANGED) {
                event(new ModuleReplacementChanged((int) $change->form->getKey(), (int) $module->getKey(), $change->ownerId(), $outcome));
            }

            return $this->modules->writtenVariant($change, $module);
        });
    }
}
