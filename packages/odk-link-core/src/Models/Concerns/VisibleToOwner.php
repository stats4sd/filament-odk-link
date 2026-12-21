<?php

namespace Stats4sd\OdkLink\Core\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;

/**
 * For the top-level tables only, where an empty owner means "shared with every owner".
 *
 * On a child table an empty owner means "part of the parent", so visibility is decided here, at the ancestor.
 */
trait VisibleToOwner
{
    /**
     * Rows shared with every owner plus the given owner's own rows. With no owner, shared rows only.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, Model | int | null $owner): void
    {
        $ownerId = $owner instanceof Model
            ? app(ConfiguredModels::class)->validateOwner($owner)->getKey()
            : $owner;

        $query->where(function (Builder $query) use ($ownerId): void {
            $query->whereNull($this->qualifyColumn('owner_id'));

            if ($ownerId !== null) {
                $query->orWhere($this->qualifyColumn('owner_id'), $ownerId);
            }
        });
    }
}
