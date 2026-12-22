<?php

namespace Stats4sd\OdkLink\Core\Forms;

use Stats4sd\OdkLink\Core\Enums\ManagedBy;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedRow;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;

/** The rules the module, replacement and question actions share. Used inside an owner change. */
class OwnerModules
{
    public const string CREATED = 'created';

    public const string CHANGED = 'changed';

    public const string UNCHANGED = 'unchanged';

    public const string DISCARDED = 'discarded';

    public const string NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_.\-]{0,99}$/D';

    public function __construct(
        private ModuleContentStore $store,
        private FormResolver $resolver,
    ) {}

    /**
     * A live module of the template that owners may replace, read under the lock.
     *
     * @throws OwnerContentRefused `module_not_replaceable`
     */
    public function replaceable(OwnerChange $change, Module $module): Module
    {
        $module = $change->module($module);

        if ($module->owner_id !== null || $module->retired_at !== null || ! $module->is_replaceable) {
            throw OwnerContentRefused::because(OwnerContentRefused::MODULE_NOT_REPLACEABLE);
        }

        return $module;
    }

    /**
     * The owner's own module, read under the lock.
     *
     * @throws OwnerContentRefused `not_owner_module`
     */
    public function own(OwnerChange $change, Module $module): Module
    {
        $module = $change->module($module);

        if (! $change->owns($module->owner_id)) {
            throw OwnerContentRefused::because(OwnerContentRefused::NOT_OWNER_MODULE);
        }

        return $module;
    }

    /** The owner's content for the module: its replacement of a template module, or the content of its own module. */
    public function ownerVariant(OwnerChange $change, Module $module): ?ModuleVariant
    {
        return ModuleVariant::query()
            ->where('module_id', $module->getKey())
            ->when($module->owner_id === null, fn ($query) => $query->where('owner_id', $change->ownerId()))
            ->first();
    }

    /** The owner's content for the module, which the caller has just written. */
    public function writtenVariant(OwnerChange $change, Module $module): ModuleVariant
    {
        return ModuleVariant::query()
            ->where('module_id', $module->getKey())
            ->when($module->owner_id === null, fn ($query) => $query->where('owner_id', $change->ownerId()))
            ->firstOrFail();
    }

    public function templateVariant(Module $module): ?ModuleVariant
    {
        return ModuleVariant::query()->where('module_id', $module->getKey())->whereNull('owner_id')->first();
    }

    /**
     * Stores content as the owner's content of a template module, making the replacement when there is none.
     *
     * @return string `created`, `changed` or `unchanged`
     *
     * @throws OwnerContentRefused with every reason the content cannot be stored
     */
    public function replace(OwnerChange $change, Module $module, ModuleContent $content, ManagedBy $managedBy): string
    {
        $variant = $this->ownerVariant($change, $module);

        if ($variant === null) {
            $variant = ModuleVariant::query()->create([
                'module_id' => $module->getKey(),
                'owner_id' => $change->ownerId(),
                'managed_by' => $managedBy,
                'base_content_hash' => $this->templateVariant($module)?->content_hash,
            ]);

            $this->store->write($change, $variant, $content);
            $change->made();

            return self::CREATED;
        }

        $changed = $this->store->write($change, $variant, $content);

        if ($variant->managed_by !== $managedBy) {
            $variant->update(['managed_by' => $managedBy]);
        }

        if (! $changed) {
            return self::UNCHANGED;
        }

        $change->made();

        return self::CHANGED;
    }

    /**
     * A variant whose rows may be edited one by one: the owner's, and not maintained by the host.
     *
     * @throws OwnerContentRefused `not_owner_question` for the template's content, `host_managed`
     */
    public function editable(OwnerChange $change, ModuleVariant $variant): ModuleVariant
    {
        $variant = $change->variant($variant);

        if (! $change->owns($variant->owner_id ?? $variant->module?->owner_id)) {
            throw OwnerContentRefused::because(OwnerContentRefused::NOT_OWNER_QUESTION);
        }

        if ($variant->managed_by === ManagedBy::Host) {
            throw OwnerContentRefused::because(OwnerContentRefused::HOST_MANAGED);
        }

        return $variant;
    }

    /**
     * An owner's question in an editable variant, read under the lock.
     *
     * @throws OwnerContentRefused `not_owner_question`, `host_managed` or `structure_row`
     */
    public function editableQuestion(OwnerChange $change, SurveyRow $row): SurveyRow
    {
        $row = $change->row($row);
        $row->setRelation('variant', $this->editable($change, $row->variant));

        if (self::isStructure((string) $row->type)) {
            throw OwnerContentRefused::because(OwnerContentRefused::STRUCTURE_ROW);
        }

        return $row;
    }

    public static function isStructure(string $type): bool
    {
        return in_array(ResolvedRow::typeParts($type)[0], ['begin_group', 'begin_repeat', 'end_group', 'end_repeat'], true);
    }

    /**
     * Stores the edited rows of an owner's variant. An owner's own module may be left with no question.
     *
     * @param  array<string, string>  $renames
     * @param  list<string>  $exactTextOf
     */
    public function storeRows(OwnerChange $change, ModuleVariant $variant, ModuleContent $content, array $renames = [], array $exactTextOf = []): bool
    {
        return $this->store->write($change, $variant, $content, $renames, mayBeEmpty: $variant->module?->owner_id !== null, exactTextOf: $exactTextOf);
    }

    /**
     * @throws OwnerContentRefused `question_name_taken` when the form, as it resolves now, has the name in another module
     */
    public function assertNameFreeInForm(OwnerChange $change, ModuleVariant $variant, string $name): void
    {
        foreach ($this->resolver->resolve($change->form)->rows as $row) {
            if ($row->name === $name && $row->moduleId !== (int) $variant->module_id) {
                throw OwnerContentRefused::because(OwnerContentRefused::QUESTION_NAME_TAKEN, ['name' => $name]);
            }
        }
    }
}
