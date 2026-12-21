<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stats4sd\OdkLink\Core\Database\Factories\OwnerLanguageFactory;
use Stats4sd\OdkLink\Core\Models\Concerns\BelongsToOwner;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/**
 * A language an owner works in, in the owner's order.
 *
 * @property int $owner_id
 */
#[UseFactory(OwnerLanguageFactory::class)]
class OwnerLanguage extends Model implements Owned
{
    use BelongsToOwner;

    /** @use HasFactory<OwnerLanguageFactory> */
    use HasFactory;

    protected $table = 'odk_owner_languages';

    protected $fillable = [
        'owner_id',
        'language_id',
        'position',
    ];

    public function ownerId(): ?int
    {
        return $this->owner_id;
    }

    /** @return BelongsTo<Language, $this> */
    public function language(): BelongsTo
    {
        return $this->belongsTo(Language::class);
    }
}
