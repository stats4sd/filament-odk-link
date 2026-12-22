<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stats4sd\OdkLink\Core\Database\Factories\EntityFactory;
use Stats4sd\OdkLink\Core\Enums\EntityOrigin;
use Stats4sd\OdkLink\Core\Models\Concerns\BelongsToOwner;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/**
 * One entity of a list. `deleted_at` marks a deletion still to be pushed to ODK Central; it is not a soft delete.
 */
#[UseFactory(EntityFactory::class)]
class Entity extends Model implements Owned
{
    use BelongsToOwner;

    /** @use HasFactory<EntityFactory> */
    use HasFactory;

    protected $table = 'odk_entities';

    protected $fillable = [
        'entity_list_id',
        'owner_id',
        'uuid',
        'label',
        'properties',
        'origin',
        'submission_id',
    ];

    protected $attributes = [
        'properties' => '{}',
    ];

    protected function casts(): array
    {
        return [
            'properties' => 'array',
            'origin' => EntityOrigin::class,
            'pushed_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function ownerId(): ?int
    {
        return $this->owner_id ?? $this->entityList?->ownerId();
    }

    /** @return BelongsTo<EntityList, $this> */
    public function entityList(): BelongsTo
    {
        return $this->belongsTo(EntityList::class);
    }

    /** @return BelongsTo<Submission, $this> */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(Submission::class);
    }
}
