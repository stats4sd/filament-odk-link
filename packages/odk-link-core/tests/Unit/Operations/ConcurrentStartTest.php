<?php

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Exceptions\OperationAlreadyRunning;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Tests\Support\WithoutWrappingTransaction;

/*
 * F8 / L83: the one real race. Two database connections start an import of the same template. The rest of
 * the suite proves the lock with sequential calls inside one transaction; this proves that a start which has
 * not committed yet already excludes another connection, and that the loser is told so instead of receiving
 * a server error.
 *
 * It runs outside the suite's wrapping transaction, because a second connection cannot see uncommitted rows,
 * and deletes the rows it commits. No threads and no sleeps: the only wait is connection B's one-second
 * lock-wait timeout.
 */

uses(WithoutWrappingTransaction::class);

const SECOND_CONNECTION = 'mysql_second';

/** Marks the templates this file commits, so its clean-up finds them even after a failed test. */
const COMMITTED_TITLE = 'Committed by ConcurrentStartTest';

beforeEach(function () {
    $this->firstConnection = config('database.default');

    config()->set('database.connections.' . SECOND_CONNECTION, config("database.connections.{$this->firstConnection}"));
    DB::connection(SECOND_CONNECTION)->statement('set session innodb_lock_wait_timeout = 1');
});

afterEach(function () {
    DB::setDefaultConnection($this->firstConnection);

    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    DB::purge(SECOND_CONNECTION);

    $committed = DB::table('odk_templates')->where('title', COMMITTED_TITLE);

    DB::table('odk_operations')->where('subject_type', 'odk_template')->whereIn('subject_id', $committed->clone()->select('id'))->delete();
    $committed->delete();

    expect(DB::table('odk_operations')->count())->toBe(0)
        ->and(DB::table('odk_templates')->count())->toBe(0);
});

/** A template committed on connection A, so connection B can see it. */
function committedTemplate(): Template
{
    return Template::factory()->create(['title' => COMMITTED_TITLE]);
}

/** Runs a start on connection B, as a second request would. */
function startOnSecondConnection(Template $template): Operation
{
    DB::setDefaultConnection(SECOND_CONNECTION);

    try {
        return startOperation(OperationType::TemplateImport, $template);
    } finally {
        DB::setDefaultConnection(test()->firstConnection);
    }
}

it('refuses a start on a second connection while the first has not committed, and after it has', function () {
    $template = committedTemplate();

    DB::beginTransaction();
    $first = startOperation(OperationType::TemplateImport, $template);

    // B waits on A's uncommitted insert, times out, and reports the lock instead of error 1205.
    expect(fn () => startOnSecondConnection($template))
        ->toThrow(fn (OperationAlreadyRunning $refusal) => expect($refusal->operationId)->toBeNull());

    DB::commit();

    // B now meets the committed row on the unique key and can name the holder.
    expect(fn () => startOnSecondConnection($template))
        ->toThrow(fn (OperationAlreadyRunning $refusal) => expect($refusal->operationId)->toBe($first->id));

    expect(DB::connection(SECOND_CONNECTION)->table('odk_operations')->where('subject_id', $template->id)->get())
        ->toHaveCount(1)
        ->and(DB::connection(SECOND_CONNECTION)->table('odk_operations')->where('subject_id', $template->id)->whereNull('finished_at')->value('id'))->toBe($first->id);
});

it('lets the second connection start once the first has rolled back', function () {
    $template = committedTemplate();

    DB::beginTransaction();
    startOperation(OperationType::TemplateImport, $template);

    expect(fn () => startOnSecondConnection($template))->toThrow(OperationAlreadyRunning::class);

    DB::rollBack();

    $second = startOnSecondConnection($template);

    expect($second->status)->toBe(OperationStatus::Queued)
        ->and(DB::table('odk_operations')->where('subject_id', $template->id)->pluck('id')->all())->toBe([$second->id]);
});

it('takes over an expired run that another connection committed', function () {
    $template = committedTemplate();
    $abandoned = startOperation(OperationType::TemplateImport, $template);

    $this->travel(901)->seconds();
    $successor = startOnSecondConnection($template);

    expect(DB::table('odk_operations')->where('id', $abandoned->id)->value('failure_code'))->toBe('timed_out')
        ->and(DB::table('odk_operations')->where('subject_id', $template->id)->whereNull('finished_at')->value('id'))->toBe($successor->id);
});
