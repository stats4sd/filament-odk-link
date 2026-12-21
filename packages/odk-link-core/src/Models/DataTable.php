<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stats4sd\OdkLink\Core\Database\Factories\DataTableFactory;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpact;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpactBuilder;
use Stats4sd\OdkLink\Core\Deletion\ReportsDeletionImpact;
use Stats4sd\OdkLink\Core\Models\Concerns\BelongsToOwner;
use Stats4sd\OdkLink\Core\Models\Concerns\GuardsDeletion;
use Stats4sd\OdkLink\Core\Models\Concerns\VisibleToOwner;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/**
 * A table of collected data. With no owner its structure is shared; a private template's tables take its owner.
 *
 * @property int|null $owner_id
 * @property-read int $owner_key
 */
#[UseFactory(DataTableFactory::class)]
class DataTable extends Model implements Owned, ReportsDeletionImpact
{
    use BelongsToOwner;
    use GuardsDeletion;

    /** @use HasFactory<DataTableFactory> */
    use HasFactory;

    use VisibleToOwner;

    protected $table = 'odk_data_tables';

    protected $fillable = [
        'owner_id',
        'name',
        'label',
        'key_variable',
    ];

    public function ownerId(): ?int
    {
        return $this->owner_id;
    }

    /** @return HasMany<Variable, $this> */
    public function variables(): HasMany
    {
        return $this->hasMany(Variable::class);
    }

    /** @return HasMany<DataMapping, $this> */
    public function mappings(): HasMany
    {
        return $this->hasMany(DataMapping::class);
    }

    /** @return HasMany<Record, $this> */
    public function records(): HasMany
    {
        return $this->hasMany(Record::class);
    }

    /** Refused while a record or a mapping references the table. */
    public function deletionImpact(): DeletionImpact
    {
        $database = $this->getConnection();

        return DeletionImpactBuilder::for($this, $this->label)
            ->blockPerOwner('records_exist', $database->table('odk_records')->where('data_table_id', $this->getKey()))
            ->block('in_use', $database->table('odk_data_mappings')->where('data_table_id', $this->getKey())->count())
            ->build();
    }
}
