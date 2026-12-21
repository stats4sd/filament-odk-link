<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stats4sd\OdkLink\Core\Database\Factories\HiddenChoiceFactory;
use Stats4sd\OdkLink\Core\Models\Concerns\BelongsToOwner;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/**
 * One owner's decision to leave a template choice out of its forms.
 *
 * @property int $owner_id
 */
#[UseFactory(HiddenChoiceFactory::class)]
class HiddenChoice extends Model implements Owned
{
    use BelongsToOwner;

    /** @use HasFactory<HiddenChoiceFactory> */
    use HasFactory;

    protected $table = 'odk_hidden_choices';

    protected $fillable = [
        'owner_id',
        'choice_id',
    ];

    public function ownerId(): ?int
    {
        return $this->owner_id;
    }

    /** @return BelongsTo<Choice, $this> */
    public function choice(): BelongsTo
    {
        return $this->belongsTo(Choice::class);
    }
}
