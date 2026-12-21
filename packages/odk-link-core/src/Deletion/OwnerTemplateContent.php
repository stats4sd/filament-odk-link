<?php

namespace Stats4sd\OdkLink\Core\Deletion;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Support\MorphAliases;

/**
 * What belongs to one form: its own rows, and its owner's content under its template. An owner has one form
 * per template (D3), so that content has no other user. The form's deletion impact counts these queries and
 * DeleteForm deletes them.
 */
final readonly class OwnerTemplateContent
{
    private TemplateContent $template;

    public function __construct(private Connection $database, private int $formId, private int $templateId, private int $ownerId)
    {
        $this->template = new TemplateContent($database, $templateId);
    }

    public static function of(Form $form): self
    {
        return new self($form->getConnection(), (int) $form->getKey(), (int) $form->template_id, (int) $form->owner_id);
    }

    public function submissions(): Builder
    {
        return $this->database->table('odk_submissions')->where('form_id', $this->formId);
    }

    public function formModules(): Builder
    {
        return $this->database->table('odk_form_modules')->where('form_id', $this->formId);
    }

    public function appUserForms(): Builder
    {
        return $this->database->table('odk_app_user_forms')->where('form_id', $this->formId);
    }

    public function builds(): Builder
    {
        return $this->database->table('odk_form_builds')->where('form_id', $this->formId);
    }

    public function operations(): Builder
    {
        return $this->database->table('odk_operations')
            ->where('subject_type', MorphAliases::aliasFor(Form::class))
            ->where('subject_id', $this->formId);
    }

    /** The owner's own modules in the template. */
    public function modules(): Builder
    {
        return $this->template->modules()->where('owner_id', $this->ownerId);
    }

    /** The owner's replacement variants, and every variant of the owner's own modules. */
    public function variants(): Builder
    {
        return $this->template->variants()->where(fn (Builder $query) => $query
            ->where('owner_id', $this->ownerId)
            ->orWhereIn('module_id', $this->modules()->select('id')));
    }

    public function surveyRows(): Builder
    {
        return $this->database->table('odk_survey_rows')->whereIn('module_variant_id', $this->variants()->select('id'));
    }

    /** The owner's own lists in the template. */
    public function choiceLists(): Builder
    {
        return $this->template->choiceLists()->where('owner_id', $this->ownerId);
    }

    /** The owner's choices in the template's lists, and every choice of the owner's own lists. */
    public function choices(): Builder
    {
        return $this->template->choices()->where(fn (Builder $query) => $query
            ->where('owner_id', $this->ownerId)
            ->orWhereIn('choice_list_id', $this->choiceLists()->select('id')));
    }

    /** The owner's hides of the template's choices, and any hide of a choice that goes. */
    public function hiddenChoices(): Builder
    {
        return $this->template->hiddenChoices()->where(fn (Builder $query) => $query
            ->where('owner_id', $this->ownerId)
            ->orWhereIn('choice_id', $this->choices()->select('id')));
    }

    /** The owner's text on the template's rows and choices, and all text of a row or choice that goes. */
    public function texts(): Builder
    {
        return $this->template->texts()->where(fn (Builder $query) => $query
            ->where('owner_id', $this->ownerId)
            ->orWhere(fn (Builder $query) => $query
                ->where('item_type', MorphAliases::aliasFor(SurveyRow::class))
                ->whereIn('item_id', $this->surveyRows()->select('id')))
            ->orWhere(fn (Builder $query) => $query
                ->where('item_type', MorphAliases::aliasFor(Choice::class))
                ->whereIn('item_id', $this->choices()->select('id'))));
    }

    public function dataMappings(): Builder
    {
        return $this->template->dataMappings()->where('owner_id', $this->ownerId);
    }

    /**
     * The stored files of the form's builds and operations.
     *
     * @return EloquentBuilder<Media>
     */
    public function media(): EloquentBuilder
    {
        return StoredMedia::query()->where(function (EloquentBuilder $query): void {
            $query
                ->where(fn (EloquentBuilder $query) => $query
                    ->where('model_type', MorphAliases::aliasFor(FormBuild::class))
                    ->whereIn('model_id', $this->builds()->select('id')))
                ->orWhere(fn (EloquentBuilder $query) => $query
                    ->where('model_type', MorphAliases::aliasFor(Operation::class))
                    ->whereIn('model_id', $this->operations()->select('id')));
        });
    }
}
