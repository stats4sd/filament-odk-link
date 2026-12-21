<?php

namespace Stats4sd\OdkLink\Core\Models\Concerns;

use Throwable;

/** Refuses an update that changes one of the model's immutable attributes. A pure refusal: it writes nothing. */
trait ImmutableAttributes
{
    public static function bootImmutableAttributes(): void
    {
        static::updating(function (self $model): void {
            $changed = array_values(array_intersect($model->immutableAttributes(), array_keys($model->getDirty())));

            if ($changed !== []) {
                throw $model->immutableAttributesChanged($changed);
            }
        });
    }

    /** @return list<string> */
    abstract public function immutableAttributes(): array;

    /** @param  list<string>  $attributes */
    abstract public function immutableAttributesChanged(array $attributes): Throwable;
}
