<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stats4sd\OdkLink\Core\Database\Factories\VariableFactory;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpact;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpactBuilder;
use Stats4sd\OdkLink\Core\Deletion\ReportsDeletionImpact;
use Stats4sd\OdkLink\Core\Models\Concerns\BelongsToOwner;
use Stats4sd\OdkLink\Core\Models\Concerns\GuardsDeletion;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/**
 * A column of a data table. With an owner it is that owner's extension of a shared table.
 *
 * @property int|null $owner_id
 * @property-read int $owner_key
 */
#[UseFactory(VariableFactory::class)]
class Variable extends Model implements Owned, ReportsDeletionImpact
{
    use BelongsToOwner;
    use GuardsDeletion;

    /** @use HasFactory<VariableFactory> */
    use HasFactory;

    protected $table = 'odk_variables';

    protected $fillable = [
        'data_table_id',
        'owner_id',
        'name',
        'label',
        'type',
        'position',
        'choice_list_id',
        'retired_at',
    ];

    protected function casts(): array
    {
        return [
            'retired_at' => 'datetime',
        ];
    }

    public function ownerId(): ?int
    {
        return $this->owner_id ?? $this->dataTable?->ownerId();
    }

    /** @return BelongsTo<DataTable, $this> */
    public function dataTable(): BelongsTo
    {
        return $this->belongsTo(DataTable::class);
    }

    /** @return BelongsTo<ChoiceList, $this> */
    public function choiceList(): BelongsTo
    {
        return $this->belongsTo(ChoiceList::class);
    }

    /** Refused while its table has records: retire the variable instead. */
    public function deletionImpact(): DeletionImpact
    {
        return DeletionImpactBuilder::for($this, $this->name)
            ->blockPerOwner('records_exist', $this->getConnection()->table('odk_records')->where('data_table_id', $this->data_table_id))
            ->build();
    }
}
