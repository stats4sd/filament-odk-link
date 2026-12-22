<?php

namespace App\Models;

use Database\Factories\TeamFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Deletion\GuardsOwnerDeletion;
use Stats4sd\OdkLink\Core\Models\Template;

/**
 * The form owner. This is the model `odk-link.models.form_owner` points at,
 * and the tenant for the team panel.
 */
class Team extends Model implements FormOwner
{
    use GuardsOwnerDeletion;

    /** @use HasFactory<TeamFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
    ];

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    public function isActiveOwner(): bool
    {
        return true;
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
