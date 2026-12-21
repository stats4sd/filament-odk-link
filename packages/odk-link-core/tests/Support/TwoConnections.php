<?php

/*
 * For the tests that need two database connections to see each other's committed rows (section 11.4 of the
 * C3 design). Such a file `uses(WithoutWrappingTransaction::class)`, calls `openSecondConnection()` in
 * `beforeEach` and `deleteCommittedRows()` in `afterEach`. No threads, no child processes and no sleeps: the
 * second connection acts from inside a hook of the first, and the only wait is its one-second lock wait.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Imports\Template\ExistingTemplateContent;
use Stats4sd\OdkLink\Core\Imports\Template\TemplateContentWriter;
use Stats4sd\OdkLink\Core\Imports\Template\TemplateImportReport;
use Stats4sd\OdkLink\Core\Imports\Template\WrittenContent;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedWorkbook;
use Stats4sd\OdkLink\Core\Models\Template;

const IMPORT_SECOND_CONNECTION = 'mysql_second_import';

/** A second connection to the test database that gives up waiting for a lock after one second. */
function openSecondConnection(): void
{
    test()->firstConnection = config('database.default');

    config()->set('database.connections.' . IMPORT_SECOND_CONNECTION, config('database.connections.' . test()->firstConnection));
    DB::connection(IMPORT_SECOND_CONNECTION)->statement('set session innodb_lock_wait_timeout = 1');
}

/**
 * Empties every package table, the media table and the host doubles' tables, and proves it. Nothing else
 * commits to this database, so everything in them was committed by the test that just ran.
 */
function deleteCommittedRows(): void
{
    DB::setDefaultConnection(test()->firstConnection);

    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    DB::purge(IMPORT_SECOND_CONNECTION);

    $tables = [...odkTables(), 'media', 'teams', 'users'];
    DB::statement('set foreign_key_checks = 0');

    try {
        foreach ($tables as $table) {
            DB::table($table)->delete();
        }
    } finally {
        DB::statement('set foreign_key_checks = 1');
    }

    foreach ($tables as $table) {
        expect(DB::table($table)->count())->toBe(0, "{$table} still holds rows");
    }
}

/**
 * Runs the closure as a second request would: on the other connection, with its one-second lock wait. A model
 * remembers the connection it was loaded on, so the closure is handed the template as that request would
 * have loaded it.
 *
 * @param  Closure(Template): mixed  $work
 */
function onSecondConnection(Template $template, Closure $work): mixed
{
    DB::setDefaultConnection(IMPORT_SECOND_CONNECTION);

    try {
        return $work(Template::query()->findOrFail($template->getKey()));
    } finally {
        DB::setDefaultConnection(test()->firstConnection);
    }
}

/** Binds a content writer that calls the closure once, after it has written and before the import commits. */
function pauseAfterWriting(Closure $whilePaused): void
{
    app()->instance(TemplateContentWriter::class, new class($whilePaused) extends TemplateContentWriter
    {
        public function __construct(private ?Closure $whilePaused) {}

        public function write(Template $template, ParsedWorkbook $workbook, ExistingTemplateContent $existing, TemplateImportReport $report): WrittenContent
        {
            $written = parent::write($template, $workbook, $existing, $report);

            if ($this->whilePaused !== null) {
                [$whilePaused, $this->whilePaused] = [$this->whilePaused, null];
                $whilePaused();
            }

            return $written;
        }
    });
}
