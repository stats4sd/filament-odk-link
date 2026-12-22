<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Stats4sd\OdkLink\Core\Database\Factories\ChoiceFactory;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpact;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpactBuilder;
use Stats4sd\OdkLink\Core\Deletion\ReportsDeletionImpact;
use Stats4sd\OdkLink\Core\Models\Concerns\BelongsToOwner;
use Stats4sd\OdkLink\Core\Models\Concerns\GuardsDeletion;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;
use Stats4sd\OdkLink\Core\Support\MorphAliases;

/**
 * A choice in a list: the template's (no owner) or one an owner added.
 *
 * @property int|null $owner_id
 * @property-read int $owner_key
 */
#[UseFactory(ChoiceFactory::class)]
class Choice extends Model implements Owned, ReportsDeletionImpact
{
    use BelongsToOwner;
    use GuardsDeletion;

    /** @use HasFactory<ChoiceFactory> */
    use HasFactory;

    protected $table = 'odk_choices';

    protected $fillable = [
        'choice_list_id',
        'owner_id',
        'name',
        'filter_key',
        'position',
        'extra',
        'retired_at',
    ];

    protected $attributes = [
        'extra' => '[]',
    ];

    protected function casts(): array
    {
        return [
            'extra' => 'array',
            'retired_at' => 'datetime',
        ];
    }

    public function ownerId(): ?int
    {
        return $this->owner_id ?? $this->choiceList?->ownerId();
    }

    /** @return BelongsTo<ChoiceList, $this> */
    public function choiceList(): BelongsTo
    {
        return $this->belongsTo(ChoiceList::class);
    }

    /** @return MorphMany<Text, $this> */
    public function texts(): MorphMany
    {
        return $this->morphMany(Text::class, 'item');
    }

    /**
     * The owners that hide this choice in their own forms.
     *
     * @return HasMany<HiddenChoice, $this>
     */
    public function hiddenBy(): HasMany
    {
        return $this->hasMany(HiddenChoice::class);
    }

    /** A template choice is refused while an owner hides it or has written text for it. */
    public function deletionImpact(): DeletionImpact
    {
        $impact = DeletionImpactBuilder::for($this, $this->name);

        if ($this->owner_id !== null) {
            return $impact->build();
        }

        $database = $this->getConnection();

        return $impact
            ->blockPerOwner('owner_content_exists', $database->table('odk_hidden_choices')->where('choice_id', $this->getKey()))
            ->blockPerOwner('owner_content_exists', $database->table('odk_texts')
                ->where('item_type', MorphAliases::aliasFor(self::class))
                ->where('item_id', $this->getKey())
                ->whereNotNull('owner_id'))
            ->build();
    }
}
