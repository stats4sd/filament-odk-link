<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;
use Stats4sd\OdkLink\Core\Deletion\DeletionBlocker;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpact;

/** A row may not be deleted yet. The message names the row and every reason, and is safe to show. */
class DeletionRefused extends RuntimeException
{
    public function __construct(public readonly DeletionImpact $impact)
    {
        $reasons = array_map(
            fn (DeletionBlocker $blocker): string => trans_choice("odk-link::deletion.blockers.{$blocker->code}", $blocker->count, ['count' => $blocker->count]),
            $impact->blockers,
        );

        parent::__construct(__('odk-link::deletion.refused', ['label' => $impact->label, 'reasons' => implode(' ', $reasons)]));
    }

    public static function because(DeletionImpact $impact): self
    {
        return new self($impact);
    }

    /** @return list<string> */
    public function blockerCodes(): array
    {
        return array_map(fn (DeletionBlocker $blocker): string => $blocker->code, $this->impact->blockers);
    }
}
