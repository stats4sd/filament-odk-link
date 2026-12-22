<?php

namespace Stats4sd\OdkLink\Core\Tests\Support;

/** Stands in for a milestone's success event (`TemplateImportCompleted`, …): ids and scalars only. */
final readonly class TestOperationCompleted
{
    public function __construct(public int $operationId) {}
}
