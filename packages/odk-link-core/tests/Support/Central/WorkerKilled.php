<?php

namespace Stats4sd\OdkLink\Core\Tests\Support\Central;

use RuntimeException;

/** Thrown by `FakeOdkCentral::dieAfter()`: the process died after ODK Central had handled its request. */
class WorkerKilled extends RuntimeException
{
    public function __construct(string $request)
    {
        parent::__construct("The worker was killed after {$request}.");
    }
}
