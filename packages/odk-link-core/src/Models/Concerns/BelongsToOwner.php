<?php

namespace Stats4sd\OdkLink\Core\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;

/** The `owner` relation to the host's configured owner model, on a table with an `owner_id` column. */
trait BelongsToOwner
{
    use WriteOnceOwner;

    public function initializeBelongsToOwner(): void
    {
        $this->mergeCasts(['owner_id' => 'integer']);
    }

    /** @return BelongsTo<Model&FormOwner, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(app(ConfiguredModels::class)->formOwnerClass(), 'owner_id');
    }
}
