<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stats4sd\OdkLink\Core\Database\Factories\RecordFactory;
use Stats4sd\OdkLink\Core\Models\Concerns\BelongsToOwner;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/**
 * One row of a data table, extracted from one path of one submission.
 *
 * @property int $owner_id
 */
#[UseFactory(RecordFactory::class)]
class Record extends Model implements Owned
{
    use BelongsToOwner;

    /** @use HasFactory<RecordFactory> */
    use HasFactory;

    protected $table = 'odk_records';

    protected $fillable = [
        'submission_id',
        'source_path',
        'owner_id',
        'data_table_id',
        'parent_id',
        'submission_revision',
        'values',
    ];

    protected $attributes = [
        'values' => '{}',
    ];

    protected function casts(): array
    {
        return [
            'values' => 'array',
        ];
    }

    public function ownerId(): ?int
    {
        return $this->owner_id;
    }

    /** @return BelongsTo<Submission, $this> */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(Submission::class);
    }

    /** @return BelongsTo<DataTable, $this> */
    public function dataTable(): BelongsTo
    {
        return $this->belongsTo(DataTable::class);
    }

    /** @return BelongsTo<Record, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<Record, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }
}
