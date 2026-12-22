<?php

namespace Stats4sd\OdkLink\Core\Tests\Support;

/**
 * Opt-out for a test that needs two database connections to see each other's committed rows.
 *
 * RefreshDatabase wraps each test in a transaction on the connections this property names; none here. The
 * schema stays shared, so the test must delete every row it commits.
 */
trait WithoutWrappingTransaction
{
    /** @var list<string> */
    protected array $connectionsToTransact = [];
}
