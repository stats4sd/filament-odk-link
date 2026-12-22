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
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

/**
 * Keeps an owner's replacement over a template module whose content has changed since the replacement was
 * made: the replacement is no longer reported as behind the template. The form's content does not change,
 * so the form is not marked.
 */
class ConfirmReplacement
{
    public function __construct(
        private AccessGate $gate,
        private OwnerContent $content,
        private OwnerModules $modules,
    ) {}

    /**
     * @throws AccessDenied|OwnerInactive
     * @throws OwnerMismatch the module is not part of this form's template
     * @throws OwnerContentRefused `no_replacement`
     */
    public function handle(Actor $by, Form $form, Module $module): ModuleVariant
    {
        $this->gate->authorize($by, Ability::FormsManage, Access::Change, $form);

        return $this->content->change($form, MarkFormsStale::MODULE_REPLACEMENT, function (OwnerChange $change) use ($module): ModuleVariant {
            $module = $change->module($module);
            $variant = $module->owner_id === null ? $this->modules->ownerVariant($change, $module) : null;

            if ($variant === null) {
                throw OwnerContentRefused::because(OwnerContentRefused::NO_REPLACEMENT);
            }

            $variant->update(['base_content_hash' => $this->modules->templateVariant($module)?->content_hash]);

            return $variant;
        });
    }
}
