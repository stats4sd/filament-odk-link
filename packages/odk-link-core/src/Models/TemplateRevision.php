<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Stats4sd\OdkLink\Core\Contracts\PlatformUser;
use Stats4sd\OdkLink\Core\Database\Factories\TemplateRevisionFactory;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpact;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpactBuilder;
use Stats4sd\OdkLink\Core\Deletion\ReportsDeletionImpact;
use Stats4sd\OdkLink\Core\Enums\RevisionState;
use Stats4sd\OdkLink\Core\Models\Concerns\GuardsDeletion;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Stats4sd\OdkLink\Core\Support\OdkLinkStorage;

/** One uploaded workbook of a template. `imported_at` stays empty until its import succeeds. */
#[UseFactory(TemplateRevisionFactory::class)]
class TemplateRevision extends Model implements HasMedia, Owned, ReportsDeletionImpact
{
    use GuardsDeletion;

    /** @use HasFactory<TemplateRevisionFactory> */
    use HasFactory;

    use InteractsWithMedia;

    public const string WORKBOOK_COLLECTION = 'workbook';

    protected $table = 'odk_template_revisions';

    protected $fillable = [
        'template_id',
        'number',
        'checksum',
        'original_filename',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'imported_at' => 'datetime',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::WORKBOOK_COLLECTION)
            ->singleFile()
            ->useDisk(OdkLinkStorage::disk());
    }

    public function ownerId(): ?int
    {
        return $this->template?->ownerId();
    }

    /** @return BelongsTo<Template, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class);
    }

    /** @return BelongsTo<Model&PlatformUser, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(app(ConfiguredModels::class)->userClass(), 'created_by');
    }

    /** @return HasMany<FormBuild, $this> */
    public function builds(): HasMany
    {
        return $this->hasMany(FormBuild::class);
    }

    /**
     * Where the revision stands. Derived, never stored: a revision's outcome is its operation's, which names
     * the revision in its context.
     */
    public function state(): RevisionState
    {
        $database = $this->getConnection();

        if ($database->table('odk_templates')->where('id', $this->template_id)->where('current_revision_id', $this->getKey())->exists()) {
            return RevisionState::Current;
        }

        if ($this->imported_at !== null) {
            return RevisionState::Imported;
        }

        $operation = $database->table('odk_operations')
            ->where('subject_type', MorphAliases::aliasFor(Template::class))
            ->where('subject_id', $this->template_id)
            ->where('type', OperationType::TemplateImport->value)
            ->where('context->revision_id', $this->getKey())
            ->orderByDesc('id')
            ->first(['finished_at']);

        return match (true) {
            $operation === null => RevisionState::Abandoned,
            $operation->finished_at === null => RevisionState::Pending,
            default => RevisionState::Failed,
        };
    }

    /** Refused while it is its template's current revision and while a form build was made from it. */
    public function deletionImpact(): DeletionImpact
    {
        $database = $this->getConnection();

        return DeletionImpactBuilder::for($this, "{$this->original_filename} (revision {$this->number})")
            ->block('is_current', $database->table('odk_templates')->where('id', $this->template_id)->where('current_revision_id', $this->getKey())->count())
            ->block('builds_exist', $database->table('odk_form_builds')->where('template_revision_id', $this->getKey())->count())
            ->remove('media', $this->media()->count())
            ->build();
    }
}
