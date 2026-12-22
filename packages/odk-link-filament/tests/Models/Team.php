<?php

namespace Stats4sd\OdkLink\Filament\Tests\Models;

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Deletion\GuardsOwnerDeletion;
use Stats4sd\OdkLink\Core\Models\Template;

class Team extends Model implements FormOwner
{
    use GuardsOwnerDeletion;

    protected $guarded = [];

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
