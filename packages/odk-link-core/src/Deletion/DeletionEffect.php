<?php

namespace Stats4sd\OdkLink\Core\Deletion;

/** Local rows of one kind that go with the deleted row. The kind is the table name without its `odk_` prefix. */
final readonly class DeletionEffect
{
    public function __construct(public string $kind, public int $count) {}

    /** @return array{kind: string, count: int} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'count' => $this->count];
    }
}
