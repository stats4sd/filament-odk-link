<?php

namespace Stats4sd\OdkLink\Core\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Exceptions\OwnerIsImmutable;

/** Refuses an update that changes `owner_id`. A pure refusal: it writes nothing. */
trait WriteOnceOwner
{
    public static function bootWriteOnceOwner(): void
    {
        static::updating(function (Model $model): void {
            if ($model->isDirty('owner_id')) {
                throw OwnerIsImmutable::for($model);
            }
        });
    }
}
