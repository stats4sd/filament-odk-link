<?php

namespace Stats4sd\OdkLink\Core\Actions;

use InvalidArgumentException;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\ModuleSettingsRefused;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Support\TemplateLock;

/**
 * Sets what an administrator decides about a template module: whether an owner may leave it out, whether an
 * owner may replace its content, and its label. The two flags are independent. A workbook carries none of
 * the three, so no import sets or resets them.
 *
 * Making an optional module mandatory puts it back into every form that had left it out, and marks those
 * forms as possibly out of date: a mandatory module cannot be left out. Making a module optional changes no
 * form. Whether a module is replaceable changes what an owner may do, never a form.
 */
class SetModuleSettings
{
    public function __construct(
        private AccessGate $gate,
        private TemplateLock $lock,
        private MarkFormsStale $stale,
    ) {}

    /**
     * @param  ?string  $label  Null keeps the label.
     *
     * @throws AccessDenied|OwnerInactive
     * @throws ModuleSettingsRefused for an owner's own module, or when owners have replaced a module that would stop being replaceable; nothing is changed
     * @throws InvalidArgumentException for an empty label or one longer than 255 characters
     */
    public function handle(Actor $by, Module $module, bool $isOptional, bool $isReplaceable, ?string $label = null): Module
    {
        $this->gate->authorize($by, Ability::TemplatesManage, Access::Change, $module);

        if ($module->owner_id !== null) {
            throw ModuleSettingsRefused::because(ModuleSettingsRefused::OWNER_MODULE);
        }

        $label = $label === null ? null : trim($label);

        if ($label !== null && ($label === '' || mb_strlen($label) > 255)) {
            throw new InvalidArgumentException('A module label must hold between 1 and 255 characters.');
        }

        $database = $module->getConnection();

        return $database->transaction(function () use ($module, $isOptional, $isReplaceable, $label, $database): Module {
            // Exclusive: an owner replacing the module or a form being created waits, or is seen here.
            $this->lock->exclusive($module->template()->firstOrFail());
            $module->refresh();

            if ($module->is_replaceable && ! $isReplaceable) {
                $replacedBy = $database->table('odk_module_variants')
                    ->where('module_id', $module->getKey())
                    ->whereNotNull('owner_id')
                    ->orderBy('owner_id')
                    ->pluck('owner_id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->all();

                if ($replacedBy !== []) {
                    throw ModuleSettingsRefused::because(ModuleSettingsRefused::REPLACEMENTS_EXIST, $replacedBy);
                }
            }

            $becomesMandatory = $module->is_optional && ! $isOptional;

            // Unchanged values write nothing.
            $module->update([
                'is_optional' => $isOptional,
                'is_replaceable' => $isReplaceable,
                'label' => $label ?? $module->label,
            ]);

            if ($becomesMandatory) {
                $this->includeEverywhere($module);
            }

            return $module;
        });
    }

    /** A mandatory module cannot be left out: every form that had left it out takes it back, and is marked. */
    private function includeEverywhere(Module $module): void
    {
        $leftOut = $module->getConnection()->table('odk_form_modules')->where('module_id', $module->getKey())->where('included', false);
        $formIds = (clone $leftOut)->orderBy('form_id')->pluck('form_id')->map(fn (mixed $id): int => (int) $id)->all();

        if ($formIds === []) {
            return;
        }

        $leftOut->update(['included' => true, 'updated_at' => now()]);
        $this->stale->forForms($formIds, MarkFormsStale::MODULE_SETTINGS);
    }
}
