<?php

namespace Stats4sd\OdkLink\Core\Support;

use Stats4sd\OdkLink\Core\Contracts\SubmissionProcessor;

class NullSubmissionProcessor implements SubmissionProcessor
{
    public function process(SubmissionChange $change): void {}
}
