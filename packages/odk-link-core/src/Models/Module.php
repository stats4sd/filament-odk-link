<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Stats4sd\OdkLink\Core\Database\Factories\ModuleFactory;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpact;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpactBuilder;
use Stats4sd\OdkLink\Core\Deletion\ReportsDeletionImpact;
use Stats4sd\OdkLink\Core\Models\Concerns\BelongsToOwner;
use Stats4sd\OdkLink\Core\Models\Concerns\GuardsDeletion;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/**
 * A module of a template. With no owner it is part of the template; with one it is that owner's own module.
 *
 * @property int|null $owner_id
 * @property-read int $owner_key
 */
#[UseFactory(ModuleFactory::class)]
class Module extends Model implements Owned, ReportsDeletionImpact
{
    use BelongsToOwner;
    use GuardsDeletion;

    /** @use HasFactory<ModuleFactory> */
    use HasFactory;

    protected $table = 'odk_modules';

    protected $fillable = [
        'template_id',
        'owner_id',
        'key',
        'label',
        'position',
        'is_optional',
        'is_replaceable',
        'retired_at',
    ];

    protected function casts(): array
    {
        return [
            'is_optional' => 'boolean',
            'is_replaceable' => 'boolean',
            'retired_at' => 'datetime',
        ];
    }

    public function ownerId(): ?int
    {
        return $this->owner_id ?? $this->template?->ownerId();
    }

    /** @return BelongsTo<Template, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class);
    }

    /** @return HasMany<ModuleVariant, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(ModuleVariant::class);
    }

    /**
     * The template's own content for this module, as opposed to an owner's replacement.
     *
     * @return HasOne<ModuleVariant, $this>
     */
    public function templateVariant(): HasOne
    {
        return $this->hasOne(ModuleVariant::class)->whereNull('owner_id');
    }

    /** @return HasMany<FormModule, $this> */
    public function formModules(): HasMany
    {
        return $this->hasMany(FormModule::class);
    }

    /** Refused while a form selects the module and while another owner has a variant of it. */
    public function deletionImpact(): DeletionImpact
    {
        $database = $this->getConnection();
        $formModules = $database->table('odk_form_modules')->where('module_id', $this->getKey());

        return DeletionImpactBuilder::for($this, $this->label)
            ->blockPerOwner('forms_use_module', $database->table('odk_forms')->whereIn('id', $formModules->select('form_id')))
            ->blockPerOwner('owner_content_exists', $database->table('odk_module_variants')
                ->where('module_id', $this->getKey())
                ->whereNotNull('owner_id')
                ->when($this->owner_id !== null, fn ($query) => $query->where('owner_id', '<>', $this->owner_id)))
            ->build();
    }
}
