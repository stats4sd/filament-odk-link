<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stats4sd\OdkLink\Core\Database\Factories\ProjectFactory;
use Stats4sd\OdkLink\Core\Models\Concerns\BelongsToOwner;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/**
 * An owner's project on ODK Central. The one row with no owner is the platform's own project.
 *
 * @property int|null $owner_id
 * @property-read int $owner_key
 */
#[UseFactory(ProjectFactory::class)]
class Project extends Model implements Owned
{
    use BelongsToOwner;

    /** @use HasFactory<ProjectFactory> */
    use HasFactory;

    protected $table = 'odk_projects';

    protected $fillable = [
        'owner_id',
        'central_project_id',
        'name',
    ];

    protected function casts(): array
    {
        return [
            'archived_at' => 'datetime',
        ];
    }

    public function ownerId(): ?int
    {
        return $this->owner_id;
    }

    /** @return HasMany<AppUser, $this> */
    public function appUsers(): HasMany
    {
        return $this->hasMany(AppUser::class);
    }
}
