<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stats4sd\OdkLink\Core\Database\Factories\ProjectFactory;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpact;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpactBuilder;
use Stats4sd\OdkLink\Core\Deletion\ReportsDeletionImpact;
use Stats4sd\OdkLink\Core\Models\Concerns\BelongsToOwner;
use Stats4sd\OdkLink\Core\Models\Concerns\GuardsDeletion;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/**
 * An owner's project on ODK Central. The one row with no owner is the platform's own project.
 *
 * @property int|null $owner_id
 * @property-read int $owner_key
 */
#[UseFactory(ProjectFactory::class)]
class Project extends Model implements Owned, ReportsDeletionImpact
{
    use BelongsToOwner;
    use GuardsDeletion;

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

    /** Refused while the project has an app user or its owner has a form. */
    public function deletionImpact(): DeletionImpact
    {
        $database = $this->getConnection();

        return DeletionImpactBuilder::for($this, $this->name)
            ->block('in_use', $database->table('odk_app_users')->where('project_id', $this->getKey())->count())
            ->block('in_use', $this->owner_id === null ? 0 : $database->table('odk_forms')->where('owner_id', $this->owner_id)->count(), [$this->owner_id])
            ->build();
    }
}
