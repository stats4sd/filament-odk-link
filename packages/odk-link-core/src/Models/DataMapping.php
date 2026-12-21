<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stats4sd\OdkLink\Core\Database\Factories\DataMappingFactory;
use Stats4sd\OdkLink\Core\Models\Concerns\BelongsToOwner;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/**
 * Which data table the answers at one path of a template go to. The empty path is the form's root.
 *
 * @property int|null $owner_id
 * @property-read int $owner_key
 */
#[UseFactory(DataMappingFactory::class)]
class DataMapping extends Model implements Owned
{
    use BelongsToOwner;

    /** @use HasFactory<DataMappingFactory> */
    use HasFactory;

    protected $table = 'odk_data_mappings';

    protected $fillable = [
        'template_id',
        'owner_id',
        'path',
        'data_table_id',
        'is_override',
    ];

    protected function casts(): array
    {
        return [
            'is_override' => 'boolean',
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

    /** @return BelongsTo<DataTable, $this> */
    public function dataTable(): BelongsTo
    {
        return $this->belongsTo(DataTable::class);
    }
}
