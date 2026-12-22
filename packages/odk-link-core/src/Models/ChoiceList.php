<?php

namespace Stats4sd\OdkLink\Core\Models;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Stats4sd\OdkLink\Core\Database\Factories\ChoiceListFactory;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpact;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpactBuilder;
use Stats4sd\OdkLink\Core\Deletion\ReportsDeletionImpact;
use Stats4sd\OdkLink\Core\Models\Concerns\BelongsToOwner;
use Stats4sd\OdkLink\Core\Models\Concerns\GuardsDeletion;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;

/**
 * A choice list of one template. Lists with the same name in two templates are independent rows.
 *
 * @property int|null $owner_id
 * @property-read int $owner_key
 */
#[UseFactory(ChoiceListFactory::class)]
class ChoiceList extends Model implements Owned, ReportsDeletionImpact
{
    use BelongsToOwner;
    use GuardsDeletion;

    /** @use HasFactory<ChoiceListFactory> */
    use HasFactory;

    protected $table = 'odk_choice_lists';

    protected $fillable = [
        'template_id',
        'owner_id',
        'list_name',
        'owners_may_add',
        'owners_may_hide',
        'extra_fields',
        'retired_at',
    ];

    protected $attributes = [
        'extra_fields' => '[]',
    ];

    protected function casts(): array
    {
        return [
            'owners_may_add' => 'boolean',
            'owners_may_hide' => 'boolean',
            'extra_fields' => 'array',
            'retired_at' => 'datetime',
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

    /** @return HasMany<Choice, $this> */
    public function choices(): HasMany
    {
        return $this->hasMany(Choice::class);
    }

    /** Refused while a survey row or attachment references the list and while another owner has a choice in it. */
    public function deletionImpact(): DeletionImpact
    {
        $database = $this->getConnection();

        return DeletionImpactBuilder::for($this, $this->list_name)
            ->block('in_use', $database->table('odk_survey_rows')->where('choice_list_id', $this->getKey())->count())
            ->block('in_use', $database->table('odk_template_attachments')->where('choice_list_id', $this->getKey())->count())
            ->blockPerOwner('owner_content_exists', $database->table('odk_choices')
                ->where('choice_list_id', $this->getKey())
                ->whereNotNull('owner_id')
                ->when($this->owner_id !== null, fn ($query) => $query->where('owner_id', '<>', $this->owner_id)))
            ->build();
    }
}
