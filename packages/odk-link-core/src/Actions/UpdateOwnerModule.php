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
use Stats4sd\OdkLink\Core\Forms\OwnerChange;
use Stats4sd\OdkLink\Core\Forms\OwnerContent;
use Stats4sd\OdkLink\Core\Forms\OwnerModules;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

/** Renames an owner's own module. The label it already has writes nothing and marks nothing. */
class UpdateOwnerModule
{
    public function __construct(
        private AccessGate $gate,
        private OwnerContent $content,
        private OwnerModules $modules,
    ) {}

    /**
     * @throws AccessDenied|OwnerInactive
     * @throws OwnerMismatch the module is not part of this form's template, or is another owner's
     * @throws OwnerContentRefused `not_owner_module`
     */
    public function handle(Actor $by, Form $form, Module $module, string $label): Module
    {
        $this->gate->authorize($by, Ability::FormsManage, Access::Change, $form);

        return $this->content->change($form, MarkFormsStale::MODULE_SELECTION, function (OwnerChange $change) use ($module, $label): Module {
            $module = $this->modules->own($change, $module);
            $module->fill(['label' => $label]);

            if ($module->isDirty()) {
                $module->save();
                $change->made();
            }

            return $module;
        });
    }
}
