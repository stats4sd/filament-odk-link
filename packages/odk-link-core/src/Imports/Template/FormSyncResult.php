<?php

namespace Stats4sd\OdkLink\Core\Imports\Template;

/** What bringing forms in line with their template's modules did. */
final readonly class FormSyncResult
{
    /**
     * @param  list<int>  $synced  Ids of the forms that were looked at and belong to an active owner.
     * @param  list<int>  $skippedInactive  Ids of the forms left alone because their owner is inactive or gone.
     * @param  list<int>  $gained  Ids of the synced forms that were given at least one module.
     */
    public function __construct(
        public array $synced = [],
        public array $skippedInactive = [],
        public int $modulesAdded = 0,
        public array $gained = [],
    ) {}
}
