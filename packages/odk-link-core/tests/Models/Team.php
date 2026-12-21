<?php

namespace Stats4sd\OdkLink\Core\Tests\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Deletion\GuardsOwnerDeletion;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Tests\Database\Factories\TeamFactory;

/**
 * The host owner double. It uses the optional deletion guard, as a host that wants a reason instead of a
 * foreign key error would.
 *
 * @property string $name
 * @property Carbon|null $archived_at
 */
class Team extends Model implements FormOwner
{
    use GuardsOwnerDeletion;
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'archived_at' => 'datetime',
        ];
    }

    protected static function newFactory(): TeamFactory
    {
        return TeamFactory::new();
    }

    public function notes(): MorphMany
    {
        return $this->morphMany(Note::class, 'notable');
    }

    public function isActiveOwner(): bool
    {
        return $this->archived_at === null;
    }

    public function receivesTemplate(Template $template): bool
    {
        return true;
    }

    public function ownerName(): string
    {
        return $this->name;
    }
}
