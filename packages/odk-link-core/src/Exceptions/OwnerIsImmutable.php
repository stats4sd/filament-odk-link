<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/** The owner of a row is set when the row is created and never changed: moving a row between owners is not a designed operation. */
class OwnerIsImmutable extends LogicException
{
    public static function for(Model $model): self
    {
        return new self("The owner of {$model->getTable()} row [{$model->getKey()}] cannot be changed after it is created.");
    }
}
