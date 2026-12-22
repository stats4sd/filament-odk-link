<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;

/** The owner is being archived, which blocks every other start for it. The message is safe to show. */
class OwnerArchiving extends RuntimeException
{
    public function __construct(public readonly int $archiveOperationId)
    {
        parent::__construct(__('odk-link::operations.refusals.owner_archiving'));
    }
}
