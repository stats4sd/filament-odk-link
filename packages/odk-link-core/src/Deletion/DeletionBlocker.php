<?php

namespace Stats4sd\OdkLink\Core\Deletion;

/** One reason a row may not be deleted: a code from the guarded-model table, how many rows are in the way and whose they are. */
final readonly class DeletionBlocker
{
    /** @param  list<int>  $ownerIds */
    public function __construct(public string $code, public int $count, public array $ownerIds = []) {}

    /** @return array{code: string, count: int, owners: list<int>} */
    public function toArray(): array
    {
        return ['code' => $this->code, 'count' => $this->count, 'owners' => $this->ownerIds];
    }
}
