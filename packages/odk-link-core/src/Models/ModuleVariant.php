<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stats4sd\OdkLink\Core\Database\Factories\ModuleVariantFactory;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpact;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpactBuilder;
use Stats4sd\OdkLink\Core\Deletion\ReportsDeletionImpact;
use Stats4sd\OdkLink\Core\Enums\ManagedBy;
use Stats4sd\OdkLink\Core\Models\Concerns\BelongsToOwner;
use Stats4sd\OdkLink\Core\Models\Concerns\GuardsDeletion;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/**
 * The content of a module: the template's (no owner) or one owner's replacement.
 *
 * @property int|null $owner_id
 * @property-read int $owner_key
 */
#[UseFactory(ModuleVariantFactory::class)]
class ModuleVariant extends Model implements Owned, ReportsDeletionImpact
{
    use BelongsToOwner;
    use GuardsDeletion;

    /** @use HasFactory<ModuleVariantFactory> */
    use HasFactory;

    protected $table = 'odk_module_variants';

    protected $fillable = [
        'module_id',
        'owner_id',
        'managed_by',
        'content_hash',
        'base_content_hash',
    ];

    protected function casts(): array
    {
        return [
            'managed_by' => ManagedBy::class,
        ];
    }

    public function ownerId(): ?int
    {
        return $this->owner_id ?? $this->module?->ownerId();
    }

    /** @return BelongsTo<Module, $this> */
    public function module(): BelongsTo
    {
        return $this->belongsTo(Module::class);
    }

    /** @return HasMany<SurveyRow, $this> */
    public function surveyRows(): HasMany
    {
        return $this->hasMany(SurveyRow::class);
    }

    /** A template variant is removed only with its module, by an import. An owner's replacement may go. */
    public function deletionImpact(): DeletionImpact
    {
        return DeletionImpactBuilder::for($this, $this->module?->label)
            ->block('template_content', $this->owner_id === null ? 1 : 0)
            ->remove('survey_rows', $this->surveyRows()->count())
            ->build();
    }
}
