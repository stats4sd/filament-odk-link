<?php

namespace Stats4sd\OdkLink\Core\Actions;

/** What distributing a template did, owner by owner: every owner looked at is in exactly one of the four. */
final readonly class DistributionResult
{
    /**
     * @param  list<int>  $created  Ids of the forms made.
     * @param  int  $existing  Owners that already had their form. It is left as it is.
     * @param  int  $notEligible  Active owners whose `receivesTemplate()` said no.
     * @param  int  $inactive  Owners that are not active.
     */
    public function __construct(
        public array $created = [],
        public int $existing = 0,
        public int $notEligible = 0,
        public int $inactive = 0,
    ) {}
}
