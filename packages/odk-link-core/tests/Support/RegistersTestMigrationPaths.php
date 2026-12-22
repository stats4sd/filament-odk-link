<?php

namespace Stats4sd\OdkLink\Core\Tests\Support;

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\Application;

/**
 * Registers the package migrations and the host tables they constrain against
 * with the migrator, on the connection chosen by the DB_* environment
 * (defaults in phpunit.xml.dist).
 *
 * The paths are registered rather than migrated per test, so RefreshDatabase
 * builds the schema once per process with `migrate:fresh` and wraps each test
 * in a transaction. `migrate:fresh` drops every table with foreign key checks
 * off, so no teardown has to drop tables in dependency order. Migrations sort
 * by file name across both paths: the host `0001_`/`0002_` files run after
 * `0000_create_media_table` and before the package's `000_` files.
 *
 * A test that issues DDL (which MySQL commits implicitly) must use
 * ChangesSchema so the next test rebuilds the schema.
 */
trait RegistersTestMigrationPaths
{
    protected function registerTestMigrationPaths(Application $app): void
    {
        $app->afterResolving('migrator', static function (Migrator $migrator): void {
            // The package registers its migrations for publishing only.
            $migrator->path(__DIR__ . '/../../database/migrations');

            // Host-supplied tables: the form-owner model and the user model.
            $migrator->path(__DIR__ . '/../Database/migrations');
        });
    }
}
