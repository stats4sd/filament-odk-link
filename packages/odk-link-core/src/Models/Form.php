<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Stats4sd\OdkLink\Core\Database\Factories\FormFactory;
use Stats4sd\OdkLink\Core\Models\Concerns\BelongsToOwner;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/**
 * One owner's form of one template. There is at most one per owner and template.
 *
 * @property int $owner_id
 */
#[UseFactory(FormFactory::class)]
class Form extends Model implements Owned
{
    use BelongsToOwner;

    /** @use HasFactory<FormFactory> */
    use HasFactory;

    protected $table = 'odk_forms';

    protected $fillable = [
        'template_id',
        'owner_id',
        'title',
        'central_form_id',
    ];

    protected function casts(): array
    {
        return [
            'stale_since' => 'datetime',
            'last_polled_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function ownerId(): ?int
    {
        return $this->owner_id;
    }

    /** @return BelongsTo<Template, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class);
    }

    /** @return HasMany<FormModule, $this> */
    public function formModules(): HasMany
    {
        return $this->hasMany(FormModule::class);
    }

    /** @return HasMany<FormBuild, $this> */
    public function builds(): HasMany
    {
        return $this->hasMany(FormBuild::class);
    }

    /** @return BelongsTo<FormBuild, $this> */
    public function draftBuild(): BelongsTo
    {
        return $this->belongsTo(FormBuild::class, 'draft_build_id');
    }

    /** @return BelongsTo<FormBuild, $this> */
    public function publishedBuild(): BelongsTo
    {
        return $this->belongsTo(FormBuild::class, 'published_build_id');
    }

    /** @return HasMany<Submission, $this> */
    public function submissions(): HasMany
    {
        return $this->hasMany(Submission::class);
    }

    /** @return MorphMany<Operation, $this> */
    public function operations(): MorphMany
    {
        return $this->morphMany(Operation::class, 'subject');
    }
}
