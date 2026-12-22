<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stats4sd\OdkLink\Core\Database\Factories\EntityListFactory;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpact;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpactBuilder;
use Stats4sd\OdkLink\Core\Deletion\ReportsDeletionImpact;
use Stats4sd\OdkLink\Core\Enums\EntityListDelivery;
use Stats4sd\OdkLink\Core\Enums\EntityOrigin;
use Stats4sd\OdkLink\Core\Models\Concerns\BelongsToOwner;
use Stats4sd\OdkLink\Core\Models\Concerns\GuardsDeletion;
use Stats4sd\OdkLink\Core\Models\Concerns\VisibleToOwner;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/**
 * A list of reference entities. With no owner it is shared with every owner.
 *
 * @property int|null $owner_id
 * @property-read int $owner_key
 */
#[UseFactory(EntityListFactory::class)]
class EntityList extends Model implements Owned, ReportsDeletionImpact
{
    use BelongsToOwner;
    use GuardsDeletion;

    /** @use HasFactory<EntityListFactory> */
    use HasFactory;

    use VisibleToOwner;

    protected $table = 'odk_entity_lists';

    protected $fillable = [
        'owner_id',
        'name',
        'properties',
        'delivery',
    ];

    protected $attributes = [
        'properties' => '[]',
    ];

    protected function casts(): array
    {
        return [
            'properties' => 'array',
            'delivery' => EntityListDelivery::class,
            'last_synced_at' => 'datetime',
        ];
    }

    public function ownerId(): ?int
    {
        return $this->owner_id;
    }

    /** @return HasMany<Entity, $this> */
    public function entities(): HasMany
    {
        return $this->hasMany(Entity::class);
    }

    /** Refused while a template attachment names the list and while it holds entities created from submissions. */
    public function deletionImpact(): DeletionImpact
    {
        $database = $this->getConnection();

        return DeletionImpactBuilder::for($this, $this->name)
            ->block('in_use', $database->table('odk_template_attachments')->where('entity_list_name', $this->name)->count())
            ->blockPerOwner('adopted_entities_exist', $database->table('odk_entities')
                ->where('entity_list_id', $this->getKey())
                ->where('origin', EntityOrigin::Submission->value))
            ->build();
    }
}
