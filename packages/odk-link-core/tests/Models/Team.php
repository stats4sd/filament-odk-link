<?php

namespace Stats4sd\OdkLink\Core\Tests\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Tests\Database\Factories\TeamFactory;

class Team extends Model implements FormOwner
{
    use HasFactory;

    protected $guarded = [];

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
