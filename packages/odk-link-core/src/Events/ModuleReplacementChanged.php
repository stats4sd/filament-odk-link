<?php

namespace Stats4sd\OdkLink\Core\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * An owner's replacement of a template module was made, changed or discarded. Dispatched after the change
 * commits; nothing is dispatched for a call that changed nothing.
 */
final readonly class ModuleReplacementChanged implements ShouldDispatchAfterCommit
{
    /** @param  string  $change  `created`, `changed` or `discarded`. */
    public function __construct(
        public int $formId,
        public int $moduleId,
        public int $ownerId,
        public string $change,
    ) {}
}
