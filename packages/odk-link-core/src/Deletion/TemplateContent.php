<?php

namespace Stats4sd\OdkLink\Core\Deletion;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;
use Stats4sd\OdkLink\Core\Support\MorphAliases;

/**
 * Every row that exists only as part of one template, as queries. The template's deletion impact counts them
 * and DeleteTemplate deletes them, so the two cannot disagree about what goes.
 *
 * Data tables and variables are not here: two templates may feed one data table.
 */
final readonly class TemplateContent
{
    public function __construct(private Connection $database, private int $templateId) {}

    public static function of(Template $template): self
    {
        return new self($template->getConnection(), (int) $template->getKey());
    }

    public function forms(): Builder
    {
        return $this->database->table('odk_forms')->where('template_id', $this->templateId);
    }

    public function revisions(): Builder
    {
        return $this->database->table('odk_template_revisions')->where('template_id', $this->templateId);
    }

    public function attachments(): Builder
    {
        return $this->database->table('odk_template_attachments')->where('template_id', $this->templateId);
    }

    public function modules(): Builder
    {
        return $this->database->table('odk_modules')->where('template_id', $this->templateId);
    }

    public function variants(): Builder
    {
        return $this->database->table('odk_module_variants')->whereIn('module_id', $this->modules()->select('id'));
    }

    public function surveyRows(): Builder
    {
        return $this->database->table('odk_survey_rows')->whereIn('module_variant_id', $this->variants()->select('id'));
    }

    public function choiceLists(): Builder
    {
        return $this->database->table('odk_choice_lists')->where('template_id', $this->templateId);
    }

    public function choices(): Builder
    {
        return $this->database->table('odk_choices')->whereIn('choice_list_id', $this->choiceLists()->select('id'));
    }

    public function hiddenChoices(): Builder
    {
        return $this->database->table('odk_hidden_choices')->whereIn('choice_id', $this->choices()->select('id'));
    }

    /** Labels, hints and other text of the template's survey rows and choices, whoever owns the text. */
    public function texts(): Builder
    {
        return $this->database->table('odk_texts')->where(function (Builder $query): void {
            $query
                ->where(fn (Builder $query) => $query
                    ->where('item_type', MorphAliases::aliasFor(SurveyRow::class))
                    ->whereIn('item_id', $this->surveyRows()->select('id')))
                ->orWhere(fn (Builder $query) => $query
                    ->where('item_type', MorphAliases::aliasFor(Choice::class))
                    ->whereIn('item_id', $this->choices()->select('id')));
        });
    }

    public function dataMappings(): Builder
    {
        return $this->database->table('odk_data_mappings')->where('template_id', $this->templateId);
    }

    public function operations(): Builder
    {
        return $this->database->table('odk_operations')
            ->where('subject_type', MorphAliases::aliasFor(Template::class))
            ->where('subject_id', $this->templateId);
    }

    /**
     * The stored files of the template's revisions, attachments and operations.
     *
     * @return EloquentBuilder<Media>
     */
    public function media(): EloquentBuilder
    {
        return StoredMedia::query()->where(function (EloquentBuilder $query): void {
            $query
                ->where(fn (EloquentBuilder $query) => $query
                    ->where('model_type', MorphAliases::aliasFor(TemplateRevision::class))
                    ->whereIn('model_id', $this->revisions()->select('id')))
                ->orWhere(fn (EloquentBuilder $query) => $query
                    ->where('model_type', MorphAliases::aliasFor(TemplateAttachment::class))
                    ->whereIn('model_id', $this->attachments()->select('id')))
                ->orWhere(fn (EloquentBuilder $query) => $query
                    ->where('model_type', MorphAliases::aliasFor(Operation::class))
                    ->whereIn('model_id', $this->operations()->select('id')));
        });
    }
}
