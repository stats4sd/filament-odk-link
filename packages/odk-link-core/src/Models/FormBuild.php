<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Stats4sd\OdkLink\Core\Contracts\PlatformUser;
use Stats4sd\OdkLink\Core\Database\Factories\FormBuildFactory;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpact;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpactBuilder;
use Stats4sd\OdkLink\Core\Deletion\ReportsDeletionImpact;
use Stats4sd\OdkLink\Core\Enums\BuildStep;
use Stats4sd\OdkLink\Core\Exceptions\BuildIsImmutable;
use Stats4sd\OdkLink\Core\Models\Concerns\GuardsDeletion;
use Stats4sd\OdkLink\Core\Models\Concerns\ImmutableAttributes;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;
use Stats4sd\OdkLink\Core\Support\OdkLinkStorage;
use Throwable;

/**
 * The record of one form as it was built for ODK Central. Its identity, hashes, manifest and mapping never
 * change; only the deployment progress does.
 */
#[UseFactory(FormBuildFactory::class)]
class FormBuild extends Model implements HasMedia, Owned, ReportsDeletionImpact
{
    use GuardsDeletion;

    /** @use HasFactory<FormBuildFactory> */
    use HasFactory;

    use ImmutableAttributes;
    use InteractsWithMedia;

    public const string WORKBOOK_COLLECTION = 'workbook';

    public const string ATTACHMENTS_COLLECTION = 'attachments';

    /** The large JSON columns a list query must not select. */
    public const array PAYLOAD_COLUMNS = ['manifest', 'mapping', 'schema', 'progress'];

    /** Every other column, for scopeWithoutPayload(). */
    private const array LIGHT_COLUMNS = [
        'id',
        'form_id',
        'number',
        'central_version',
        'template_revision_id',
        'requested_by',
        'input_hash',
        'mapping_hash',
        'step',
        'deployed_at',
        'published_at',
        'created_at',
        'updated_at',
    ];

    protected $table = 'odk_form_builds';

    protected $fillable = [
        'form_id',
        'number',
        'central_version',
        'template_revision_id',
        'requested_by',
        'input_hash',
        'mapping_hash',
        'manifest',
        'mapping',
    ];

    protected $attributes = [
        'manifest' => '{}',
        'mapping' => '[]',
        'progress' => '{}',
    ];

    protected function casts(): array
    {
        return [
            'manifest' => 'array',
            'mapping' => 'array',
            'schema' => 'array',
            'progress' => 'array',
            'step' => BuildStep::class,
            'deployed_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::WORKBOOK_COLLECTION)
            ->singleFile()
            ->useDisk(OdkLinkStorage::disk());

        $this->addMediaCollection(self::ATTACHMENTS_COLLECTION)
            ->useDisk(OdkLinkStorage::disk());
    }

    /** @return list<string> */
    public function immutableAttributes(): array
    {
        return ['form_id', 'number', 'central_version', 'template_revision_id', 'input_hash', 'mapping_hash', 'manifest', 'mapping'];
    }

    /** @param  list<string>  $attributes */
    public function immutableAttributesChanged(array $attributes): Throwable
    {
        return BuildIsImmutable::for($this->getKey(), $attributes);
    }

    /**
     * Leaves out the manifest, mapping, schema and progress, for lists of builds.
     *
     * @param  Builder<static>  $query
     */
    public function scopeWithoutPayload(Builder $query): void
    {
        $query->select($this->qualifyColumns(self::LIGHT_COLUMNS));
    }

    public function ownerId(): ?int
    {
        return $this->form?->ownerId();
    }

    /** @return BelongsTo<Form, $this> */
    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class);
    }

    /** @return BelongsTo<TemplateRevision, $this> */
    public function templateRevision(): BelongsTo
    {
        return $this->belongsTo(TemplateRevision::class);
    }

    /** @return BelongsTo<Model&PlatformUser, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(app(ConfiguredModels::class)->userClass(), 'requested_by');
    }

    /** @return HasMany<Submission, $this> */
    public function submissions(): HasMany
    {
        return $this->hasMany(Submission::class);
    }

    /** A build is history: it is never deleted while its form exists. DeleteForm removes it with the form. */
    public function deletionImpact(): DeletionImpact
    {
        return DeletionImpactBuilder::for($this, "Build {$this->number}")
            ->block('immutable_history', $this->getConnection()->table('odk_forms')->where('id', $this->form_id)->count())
            ->build();
    }
}
