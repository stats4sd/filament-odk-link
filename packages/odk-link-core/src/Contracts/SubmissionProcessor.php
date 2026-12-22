<?php

namespace Stats4sd\OdkLink\Core\Contracts;

use Stats4sd\OdkLink\Core\Support\SubmissionChange;

interface SubmissionProcessor
{
    public function process(SubmissionChange $change): void;
}
