<?php

namespace Stats4sd\OdkLink\Core\Database;

use Illuminate\Database\Schema\Blueprint;

/** The two owner column shapes of the package schema, so they cannot drift between tables. */
final class OwnerColumns
{
    /**
     * Nullable owner plus the generated `owner_key` (0 when there is no owner), for shared-or-owned tables.
     *
     * Natural keys use `owner_key`, never `owner_id`: NULLs are distinct in a unique key. MySQL accepts only
     * RESTRICT on a foreign key over the base column of a stored generated column.
     */
    public static function sharedOrOwned(Blueprint $table): void
    {
        $table->unsignedBigInteger('owner_id')->nullable();
        $table->unsignedBigInteger('owner_key')->storedAs('coalesce(`owner_id`, 0)')->nullable(false);
        self::restrictToOwner($table);
    }

    /** NOT NULL owner, for owner-only tables. */
    public static function required(Blueprint $table): void
    {
        $table->unsignedBigInteger('owner_id');
        self::restrictToOwner($table);
    }

    private static function restrictToOwner(Blueprint $table): void
    {
        $table->foreign('owner_id')
            ->references(HostTables::ownerKeyName())
            ->on(HostTables::ownerTable())
            ->restrictOnDelete();
    }
}
