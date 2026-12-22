<?php

namespace Stats4sd\OdkLink\Core\Models\Contracts;

/**
 * A row whose access is governed by an owner.
 *
 * An empty owner on a child row means "belongs to the parent's own definition", not "shared": the governing
 * owner is the row's own, else the nearest ancestor's. Null means shared with every owner.
 */
interface Owned
{
    public function ownerId(): ?int;
}
