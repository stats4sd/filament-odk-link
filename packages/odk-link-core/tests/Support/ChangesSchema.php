<?php

namespace Stats4sd\OdkLink\Core\Tests\Support;

use Illuminate\Foundation\Testing\RefreshDatabaseState;

/**
 * Opt-out for tests that create, alter or drop tables.
 *
 * MySQL commits implicitly on DDL, so the transaction RefreshDatabase opened
 * no longer isolates the test and the schema is left changed. Marking the
 * schema as not migrated makes the next test run `migrate:fresh`.
 */
trait ChangesSchema
{
    protected function tearDownChangesSchema(): void
    {
        RefreshDatabaseState::$migrated = false;
    }
}
