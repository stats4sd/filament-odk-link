<?php

namespace Stats4sd\OdkLink\Core\Forms\Build;

use Stats4sd\OdkLink\Core\Models\Operation;

/** What one call to deploy many drafts started, and which forms it did not start and why. The ids are form ids. */
final readonly class DraftBatchResult
{
    /**
     * @param  string  $batch  The UUID every started operation carries in `context.batch`.
     * @param  list<Operation>  $started  One queued deploy per form.
     * @param  list<int>  $busy  A deploy or a publish of the form is already queued or running.
     * @param  list<int>  $denied  The actor may not deploy the form.
     * @param  list<int>  $closed  The form is closed.
     */
    public function __construct(
        public string $batch,
        public array $started,
        public array $busy,
        public array $denied,
        public array $closed,
    ) {}
}
