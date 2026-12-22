<?php

namespace Stats4sd\OdkLink\Core\Forms;

use Illuminate\Database\Connection;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;

/**
 * One owner's change under one template, while `OwnerContent::change()` holds the locks.
 *
 * It hands out the rows the change may touch, read again under the lock, and refuses a row of another
 * template or another owner before anything is read from it. It also records whether anything was written.
 */
class OwnerChange
{
    private bool $made = false;

    public function __construct(
        public readonly Form $form,
        public readonly Template $template,
    ) {}

    public function ownerId(): int
    {
        return (int) $this->form->owner_id;
    }

    public function database(): Connection
    {
        return $this->form->getConnection();
    }

    /** Call when the change wrote something the form is built from. */
    public function made(): void
    {
        $this->made = true;
    }

    public function wasMade(): bool
    {
        return $this->made;
    }

    /** The template's list, or the owner's own. */
    public function list(ChoiceList $list): ChoiceList
    {
        $list = ChoiceList::query()->find($list->getKey()) ?? throw OwnerMismatch::forgedOwner();

        $this->assertWithin($list->template_id, $list->owner_id);

        return $list;
    }

    /** A choice of a list of the template: the template's, or the owner's own. */
    public function choice(Choice $choice): Choice
    {
        $choice = Choice::query()->with('choiceList')->find($choice->getKey()) ?? throw OwnerMismatch::forgedOwner();
        $list = $choice->choiceList ?? throw OwnerMismatch::forgedOwner();

        $this->assertWithin($list->template_id, $choice->owner_id ?? $list->owner_id);

        return $choice;
    }

    /** A module of the template: the template's, or the owner's own. */
    public function module(Module $module): Module
    {
        $module = Module::query()->find($module->getKey()) ?? throw OwnerMismatch::forgedOwner();

        $this->assertWithin($module->template_id, $module->owner_id);

        return $module;
    }

    /** A variant of a module of the template: the template's content, or the owner's. */
    public function variant(ModuleVariant $variant): ModuleVariant
    {
        $variant = ModuleVariant::query()->with('module')->find($variant->getKey()) ?? throw OwnerMismatch::forgedOwner();
        $module = $variant->module ?? throw OwnerMismatch::forgedOwner();

        $this->assertWithin($module->template_id, $variant->owner_id ?? $module->owner_id);

        return $variant;
    }

    /** A survey row of the template's content, or of the owner's. */
    public function row(SurveyRow $row): SurveyRow
    {
        $row = SurveyRow::query()->with('variant.module')->find($row->getKey()) ?? throw OwnerMismatch::forgedOwner();
        $variant = $row->variant ?? throw OwnerMismatch::forgedOwner();
        $module = $variant->module ?? throw OwnerMismatch::forgedOwner();

        $this->assertWithin($module->template_id, $variant->owner_id ?? $module->owner_id);

        return $row;
    }

    /** True when the row with this owner column is the owner's own and not the template's. */
    public function owns(?int $ownerId): bool
    {
        return $ownerId !== null && $ownerId === $this->ownerId();
    }

    /**
     * A row that is gone, of another template or of another owner is the same refusal: nothing about it is
     * told to the caller.
     *
     * @throws OwnerMismatch
     */
    private function assertWithin(mixed $templateId, mixed $ownerId): void
    {
        if ((int) $templateId !== (int) $this->template->getKey()) {
            throw OwnerMismatch::forgedOwner();
        }

        if ($ownerId !== null && (int) $ownerId !== $this->ownerId()) {
            throw OwnerMismatch::forgedOwner();
        }
    }
}
