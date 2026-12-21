<?php

namespace Stats4sd\OdkLink\Core\Imports\Template;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Exceptions\TemplateNotAvailable;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;
use Stats4sd\OdkLink\Core\Support\TemplateLock;

/**
 * Gives an owner its form of a template: the form row and one module selection per current template module.
 *
 * It decides nothing about who is asking: `Actions\CreateForm` and `Actions\DistributeTemplate` authorise.
 * It does repeat every rule about the owner and the template, so neither caller can pass them by: a private
 * template only for its own owner, an active owner, a template that is imported, not withdrawn and that the
 * owner receives.
 *
 * One short transaction under the template's shared lock, so an import cannot change the modules while the
 * selection is seeded. Nothing is deployed, no operation is started and nothing is sent to ODK Central.
 */
class FormCreator
{
    public function __construct(
        private TemplateLock $lock,
        private ConfiguredModels $models,
    ) {}

    /**
     * The owner's form of the template: the existing one, unchanged, or a new one.
     *
     * @throws OwnerMismatch the template is private to another owner
     * @throws OwnerInactive
     * @throws TemplateNotAvailable withdrawn, never imported, or not for this owner
     */
    public function create(Template $template, Model & FormOwner $owner): Form
    {
        $this->models->validateOwner($owner);

        return $template->getConnection()->transaction(function () use ($template, $owner): Form {
            $this->lock->shared($template);
            // As it is now, under the lock: a withdrawal or a first import may have committed since it was loaded.
            $template = $template->fresh() ?? $template;

            $this->assertAvailable($template, $owner);

            return $this->existing($template, $owner) ?? $this->insert($template, $owner);
        });
    }

    /**
     * Privacy first: for a private template nothing else about another owner is looked at or asked.
     *
     * @throws OwnerMismatch|OwnerInactive|TemplateNotAvailable
     */
    private function assertAvailable(Template $template, Model & FormOwner $owner): void
    {
        if ($template->owner_id !== null && (string) $template->owner_id !== (string) $owner->getKey()) {
            throw OwnerMismatch::forgedOwner();
        }

        if (! $owner->isActiveOwner()) {
            throw OwnerInactive::for($owner->ownerName());
        }

        if ($template->withdrawn_at !== null) {
            throw TemplateNotAvailable::because(TemplateNotAvailable::WITHDRAWN);
        }

        if ($template->current_revision_id === null) {
            throw TemplateNotAvailable::because(TemplateNotAvailable::NOT_IMPORTED);
        }

        if (! $owner->receivesTemplate($template)) {
            throw TemplateNotAvailable::because(TemplateNotAvailable::NOT_ELIGIBLE);
        }
    }

    private function existing(Template $template, Model & FormOwner $owner, bool $locking = false): ?Form
    {
        return Form::query()
            ->where('template_id', $template->getKey())
            ->where('owner_id', $owner->getKey())
            ->when($locking, fn ($query) => $query->sharedLock())
            ->first();
    }

    private function insert(Template $template, Model & FormOwner $owner): Form
    {
        try {
            // An owner has one form per template, so the template's ODK Central form id is unique for the owner.
            $form = Form::query()->create([
                'template_id' => $template->getKey(),
                'owner_id' => $owner->getKey(),
                'title' => $template->title,
                'central_form_id' => $template->central_form_id,
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            // Another request made the owner's form between the check and the insert: that form is the answer.
            // Read with a lock: a plain read would not see a row committed after this transaction's snapshot.
            return $this->existing($template, $owner, locking: true) ?? throw $exception;
        }

        $this->seedModules($template, $form);

        return $form;
    }

    /** One selection per current template module, in template order. An optional module starts left out. */
    private function seedModules(Template $template, Form $form): void
    {
        $database = $template->getConnection();
        $now = now();

        $modules = $database->table('odk_modules')
            ->where('template_id', $template->getKey())
            ->whereNull('owner_id')
            ->whereNull('retired_at')
            ->orderBy('position')
            ->orderBy('id')
            ->get(['id', 'is_optional']);

        $selections = [];

        foreach ($modules as $index => $module) {
            $selections[] = [
                'form_id' => $form->getKey(),
                'module_id' => $module->id,
                'included' => ! $module->is_optional,
                'position' => $index + 1,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($selections, 500) as $chunk) {
            $database->table('odk_form_modules')->insert($chunk);
        }
    }
}
