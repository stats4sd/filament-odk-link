<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\ManagedBy;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Forms\ModuleContent;
use Stats4sd\OdkLink\Core\Forms\OwnerChange;
use Stats4sd\OdkLink\Core\Forms\OwnerContent;
use Stats4sd\OdkLink\Core\Forms\OwnerModules;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormModule;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

/**
 * Adds a module of the owner's own to its form, included, after a given module or at the end. It starts
 * with no question: questions are added one by one, or all at once with `ReplaceModule`.
 */
class CreateOwnerModule
{
    public function __construct(
        private AccessGate $gate,
        private OwnerContent $content,
    ) {}

    /**
     * @param  ?Module  $after  A module of the form; null puts the new module last.
     *
     * @throws AccessDenied|OwnerInactive
     * @throws OwnerMismatch `$after` is not part of this form's template, or is another owner's
     * @throws OwnerContentRefused `module_key_invalid` or `module_key_taken`
     */
    public function handle(Actor $by, Form $form, string $key, string $label, ?Module $after = null, ManagedBy $managedBy = ManagedBy::Team): Module
    {
        $this->gate->authorize($by, Ability::FormsManage, Access::Change, $form);

        return $this->content->change($form, MarkFormsStale::MODULE_SELECTION, function (OwnerChange $change) use ($key, $label, $after, $managedBy): Module {
            if (preg_match(OwnerModules::NAME_PATTERN, $key) !== 1) {
                throw OwnerContentRefused::because(OwnerContentRefused::MODULE_KEY_INVALID, ['key' => $key]);
            }

            $taken = Module::query()
                ->where('template_id', $change->template->getKey())
                ->where('key', $key)
                ->where(fn ($query) => $query->where('owner_id', $change->ownerId())->orWhere(fn ($query) => $query->whereNull('owner_id')->whereNull('retired_at')))
                ->exists();

            if ($taken) {
                throw OwnerContentRefused::because(OwnerContentRefused::MODULE_KEY_TAKEN, ['key' => $key]);
            }

            $selections = FormModule::query()->where('form_id', $change->form->getKey());
            $position = (int) (clone $selections)->max('position') + 1;

            if ($after !== null) {
                $afterPosition = (clone $selections)->where('module_id', $change->module($after)->getKey())->value('position');

                if ($afterPosition !== null) {
                    $position = (int) $afterPosition + 1;
                    (clone $selections)->where('position', '>=', $position)->increment('position');
                }
            }

            $module = Module::query()->create([
                'template_id' => $change->template->getKey(),
                'owner_id' => $change->ownerId(),
                'key' => $key,
                'label' => $label,
                'position' => (int) Module::query()->where('template_id', $change->template->getKey())->where('owner_id', $change->ownerId())->max('position') + 1,
                'is_optional' => true,
                'is_replaceable' => false,
            ]);

            ModuleVariant::query()->create([
                'module_id' => $module->getKey(),
                'managed_by' => $managedBy,
                'content_hash' => (new ModuleContent([]))->hash(),
            ]);

            FormModule::query()->create([
                'form_id' => $change->form->getKey(),
                'module_id' => $module->getKey(),
                'included' => true,
                'position' => $position,
            ]);

            $change->made();

            return $module;
        });
    }
}
