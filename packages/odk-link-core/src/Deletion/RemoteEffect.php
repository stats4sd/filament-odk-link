<?php

namespace Stats4sd\OdkLink\Core\Deletion;

/** An object on ODK Central that a delete removes or leaves behind. None is reported until C6. */
final readonly class RemoteEffect
{
    public function __construct(public string $kind, public string $identifier, public string $action) {}

    /** @return array{kind: string, identifier: string, action: string} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'identifier' => $this->identifier, 'action' => $this->action];
    }
}
