<?php

namespace Stats4sd\OdkLink\Core\Tests\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** A host model with its own polymorphic relation to the owner, outside any morph map. */
class Note extends Model
{
    protected $guarded = [];

    public function notable(): MorphTo
    {
        return $this->morphTo();
    }
}
