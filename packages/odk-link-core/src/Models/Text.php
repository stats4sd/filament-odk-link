<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Stats4sd\OdkLink\Core\Database\Factories\TextFactory;
use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Models\Concerns\BelongsToOwner;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/**
 * One translatable text of a survey row or a choice, in one language: the template's (no owner) or an owner's own wording.
 *
 * @property int|null $owner_id
 * @property-read int $owner_key
 */
#[UseFactory(TextFactory::class)]
class Text extends Model implements Owned
{
    use BelongsToOwner;

    /** @use HasFactory<TextFactory> */
    use HasFactory;

    protected $table = 'odk_texts';

    protected $fillable = [
        'item_type',
        'item_id',
        'field',
        'language_id',
        'owner_id',
        'text',
        'source_hash',
    ];

    protected function casts(): array
    {
        return [
            'field' => TextField::class,
        ];
    }

    public function ownerId(): ?int
    {
        if ($this->owner_id !== null) {
            return $this->owner_id;
        }

        $item = $this->item;

        return $item instanceof Owned ? $item->ownerId() : null;
    }

    /** @return MorphTo<Model, $this> */
    public function item(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<Language, $this> */
    public function language(): BelongsTo
    {
        return $this->belongsTo(Language::class);
    }
}
