<?php

namespace Stats4sd\OdkLink\Core\Deletion;

/** A model that can say what deleting it would remove and what forbids it. Computing it only counts: it never writes. */
interface ReportsDeletionImpact
{
    public function deletionImpact(): DeletionImpact;
}
