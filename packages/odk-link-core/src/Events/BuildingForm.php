<?php

namespace Stats4sd\OdkLink\Core\Events;

/**
 * A form is about to be built for a deploy or a publish. Dispatched synchronously, outside any transaction,
 * after the form's modules are synced and before the snapshot, so a host can refresh what it manages for
 * that owner (a host-managed module, with `ReplaceModule` or `ImportModuleReplacement`). The snapshot that
 * follows reads what the listener wrote.
 *
 * A listener must not be queued: it would not have run when the snapshot is taken. A listener that throws
 * fails the run before anything is sent to ODK Central. It is never dispatched for a preview.
 */
final readonly class BuildingForm
{
    public function __construct(
        public int $formId,
        public int $ownerId,
        public int $templateId,
        public int $operationId,
    ) {}
}
