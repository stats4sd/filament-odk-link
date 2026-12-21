<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Stats4sd\OdkLink\Core\Database\Factories\TemplateFactory;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpact;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpactBuilder;
use Stats4sd\OdkLink\Core\Deletion\ReportsDeletionImpact;
use Stats4sd\OdkLink\Core\Deletion\TemplateContent;
use Stats4sd\OdkLink\Core\Models\Concerns\BelongsToOwner;
use Stats4sd\OdkLink\Core\Models\Concerns\GuardsDeletion;
use Stats4sd\OdkLink\Core\Models\Concerns\VisibleToOwner;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/**
 * A questionnaire definition. With no owner it is shared with every owner; with one it is private to it.
 *
 * @property int|null $owner_id
 * @property-read int $owner_key
 */
#[UseFactory(TemplateFactory::class)]
class Template extends Model implements Owned, ReportsDeletionImpact
{
    use BelongsToOwner;
    use GuardsDeletion;

    /** @use HasFactory<TemplateFactory> */
    use HasFactory;

    use VisibleToOwner;

    protected $table = 'odk_templates';

    protected $fillable = [
        'owner_id',
        'title',
        'settings',
        'default_language_id',
        'central_form_id',
        'withdrawn_at',
    ];

    protected $attributes = [
        'settings' => '{}',
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'withdrawn_at' => 'datetime',
        ];
    }

    public function ownerId(): ?int
    {
        return $this->owner_id;
    }

    /** @return BelongsTo<Language, $this> */
    public function defaultLanguage(): BelongsTo
    {
        return $this->belongsTo(Language::class, 'default_language_id');
    }

    /** @return BelongsTo<TemplateRevision, $this> */
    public function currentRevision(): BelongsTo
    {
        return $this->belongsTo(TemplateRevision::class, 'current_revision_id');
    }

    /** @return HasMany<TemplateRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(TemplateRevision::class);
    }

    /** @return HasMany<Module, $this> */
    public function modules(): HasMany
    {
        return $this->hasMany(Module::class);
    }

    /** @return HasMany<ChoiceList, $this> */
    public function choiceLists(): HasMany
    {
        return $this->hasMany(ChoiceList::class);
    }

    /** @return HasMany<TemplateAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(TemplateAttachment::class);
    }

    /** @return HasMany<Form, $this> */
    public function forms(): HasMany
    {
        return $this->hasMany(Form::class);
    }

    /** @return HasMany<DataMapping, $this> */
    public function dataMappings(): HasMany
    {
        return $this->hasMany(DataMapping::class);
    }

    /** @return MorphMany<Operation, $this> */
    public function operations(): MorphMany
    {
        return $this->morphMany(Operation::class, 'subject');
    }

    /**
     * Refused while a form exists, while any owner has content under the template, and while an operation
     * is active. The effects are what DeleteTemplate removes.
     */
    public function deletionImpact(): DeletionImpact
    {
        $content = TemplateContent::of($this);
        $impact = DeletionImpactBuilder::for($this, $this->title)
            ->blockPerOwner('forms_exist', $content->forms())
            ->blockPerOwner('owner_content_exists', $content->hiddenChoices())
            ->block('operation_active', $content->operations()->whereNotNull('active_lock')->count());

        foreach ([$content->modules(), $content->variants(), $content->choiceLists(), $content->choices(), $content->texts(), $content->dataMappings(), $content->exclusiveVariables()] as $ownerContent) {
            $impact->blockPerOwner('owner_content_exists', $ownerContent->whereNotNull('owner_id'));
        }

        return $impact
            ->remove('template_revisions', $content->revisions()->count())
            ->remove('template_attachments', $content->attachments()->count())
            ->remove('modules', $content->modules()->count())
            ->remove('module_variants', $content->variants()->count())
            ->remove('survey_rows', $content->surveyRows()->count())
            ->remove('choice_lists', $content->choiceLists()->count())
            ->remove('choices', $content->choices()->count())
            ->remove('texts', $content->texts()->count())
            ->remove('data_mappings', $content->dataMappings()->count())
            ->remove('data_tables', $content->exclusiveDataTables()->count())
            ->remove('variables', $content->exclusiveVariables()->count())
            ->remove('operations', $content->operations()->count())
            ->remove('media', $content->media()->count())
            ->build();
    }
}
