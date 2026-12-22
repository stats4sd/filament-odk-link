<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Stats4sd\OdkLink\Core\Contracts\PlatformUser;
use Stats4sd\OdkLink\Core\Database\Factories\OperationFactory;
use Stats4sd\OdkLink\Core\Models\Concerns\BelongsToOwner;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;
use Stats4sd\OdkLink\Core\Operations\LockKind;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Operations\OperationSubject;
use Stats4sd\OdkLink\Core\Operations\OperationSubjectMorphTo;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;
use Stats4sd\OdkLink\Core\Support\OdkLinkStorage;

/**
 * One run of long work on a template, form, entity list or owner. Nothing is fillable: every write belongs to
 * the operations service.
 */
#[UseFactory(OperationFactory::class)]
class Operation extends Model implements HasMedia, Owned
{
    use BelongsToOwner;

    /** @use HasFactory<OperationFactory> */
    use HasFactory;

    use InteractsWithMedia;

    public const string INPUT_COLLECTION = 'input';

    protected $table = 'odk_operations';

    protected $fillable = [];

    protected $attributes = [
        'counts' => '{}',
        'errors' => '[]',
        'context' => '{}',
    ];

    protected function casts(): array
    {
        return [
            'type' => OperationType::class,
            'lock_kind' => LockKind::class,
            'active_lock' => LockKind::class,
            'status' => OperationStatus::class,
            'counts' => 'array',
            'errors' => 'array',
            'context' => 'array',
            'queued_at' => 'datetime',
            'started_at' => 'datetime',
            'heartbeat_at' => 'datetime',
            'expires_at' => 'datetime',
            'finished_at' => 'datetime',
            'notified_at' => 'datetime',
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::INPUT_COLLECTION)
            ->singleFile()
            ->useDisk(OdkLinkStorage::disk());
    }

    public function ownerId(): ?int
    {
        return $this->owner_id;
    }

    /**
     * The template, form, entity list or owner the run works on.
     *
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<Operation, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<Operation, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return BelongsTo<Model&PlatformUser, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(app(ConfiguredModels::class)->userClass(), 'requested_by');
    }

    /**
     * Lazy loading resolves the stored type before it builds the relation, so the literal `odk_owner` is
     * mapped to the configured owner class here. Eager loading goes through OperationSubjectMorphTo.
     *
     * @param  string  $target
     * @param  string  $name
     * @param  string  $type
     * @param  string  $id
     * @param  string|null  $ownerKey
     * @return MorphTo<Model, $this>
     */
    protected function morphInstanceTo($target, $name, $type, $id, $ownerKey)
    {
        if ($target !== OperationSubject::OWNER) {
            return parent::morphInstanceTo($target, $name, $type, $id, $ownerKey);
        }

        $owner = $this->newRelatedInstance(app(ConfiguredModels::class)->formOwnerClass());

        return $this->newMorphTo($owner->newQuery(), $this, $id, $ownerKey ?? $owner->getKeyName(), $type, $name);
    }

    /**
     * @template TDeclaringModel of Model
     *
     * @param  Builder<Model>  $query
     * @param  TDeclaringModel  $parent
     * @param  string  $foreignKey
     * @param  string|null  $ownerKey
     * @param  string  $type
     * @param  string  $relation
     * @return MorphTo<Model, TDeclaringModel>
     */
    protected function newMorphTo(Builder $query, Model $parent, $foreignKey, $ownerKey, $type, $relation)
    {
        return new OperationSubjectMorphTo($query, $parent, $foreignKey, $ownerKey, $type, $relation);
    }
}
