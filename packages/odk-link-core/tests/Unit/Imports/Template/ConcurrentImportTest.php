<?php

/*
 * Proof item "concurrent replacement is refused" and U4, across two database connections (section 11.4).
 * The rest of the suite proves the rules with sequential calls inside one transaction. This file proves what
 * only two connections can: that a second request is refused whatever the interleaving and leaves nothing
 * behind, that nobody sees a half-applied import, and that an import holds the template against every
 * other writer until it commits.
 *
 * It runs outside the suite's wrapping transaction and deletes every row it commits. No threads, no child
 * processes and no sleeps: the second connection acts from inside a hook of the first, and the only wait is
 * its one-second lock-wait timeout.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent;
use Stats4sd\OdkLink\Core\Actions\ImportTemplate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\OperationAlreadyRunning;
use Stats4sd\OdkLink\Core\Imports\Template\ExistingTemplateContent;
use Stats4sd\OdkLink\Core\Imports\Template\TemplateContentWriter;
use Stats4sd\OdkLink\Core\Imports\Template\TemplateImportReport;
use Stats4sd\OdkLink\Core\Imports\Template\WrittenContent;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedWorkbook;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Support\TemplateLock;
use Stats4sd\OdkLink\Core\Tests\Support\WithoutWrappingTransaction;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

uses(WithoutWrappingTransaction::class);

const IMPORT_SECOND_CONNECTION = 'mysql_second_import';

beforeEach(function () {
    $this->firstConnection = config('database.default');

    config()->set('database.connections.' . IMPORT_SECOND_CONNECTION, config("database.connections.{$this->firstConnection}"));
    DB::connection(IMPORT_SECOND_CONNECTION)->statement('set session innodb_lock_wait_timeout = 1');

    prepareImports();
});

afterEach(function () {
    DB::setDefaultConnection($this->firstConnection);

    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }

    DB::purge(IMPORT_SECOND_CONNECTION);

    // Nothing else commits to this database, so everything in these tables was committed by this file.
    $tables = [...odkTables(), 'media'];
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
});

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

function uploadsStored(): array
{
    return ['revisions' => DB::table('odk_template_revisions')->count(), 'media' => DB::table('media')->count(), 'files' => count(Storage::disk('local')->allFiles())];
}

it('refuses the request that loses the race to start, and removes the revision and the file it had stored', function () {
    Queue::fake();
    $template = Template::factory()->create();
    $winner = null;
    $raced = false;

    // The loser has passed its early check and stored its file when the winner's whole start commits. The
    // winner stores a file too, so the hook must act once only.
    Event::listen(MediaHasBeenAddedEvent::class, function () use ($template, &$winner, &$raced) {
        if (! $raced) {
            $raced = true;
            $winner = onSecondConnection($template, fn (Template $template) => app(ImportTemplate::class)->handle(Actor::system('package test'), $template, workbookUpload(workbookPath('template-v2.xlsx'))));
        }
    });

    expect(fn () => app(ImportTemplate::class)->handle(Actor::system('package test'), $template, workbookUpload(workbookPath('template-v1.xlsx'))))
        ->toThrow(function (OperationAlreadyRunning $refusal) use (&$winner) {
            expect($refusal->operationId)->toBe($winner->id);
        });

    $revision = DB::table('odk_template_revisions')->sole();

    expect($winner->status)->toBe(OperationStatus::Queued)
        ->and(uploadsStored())->toBe(['revisions' => 1, 'media' => 1, 'files' => 1])
        ->and($revision->id)->toBe($winner->context['revision_id'])
        ->and($revision->checksum)->toBe(hash_file('sha256', workbookPath('template-v2.xlsx')))
        ->and(Operation::query()->pluck('id')->all())->toBe([$winner->id]);
});

it('refuses a start on a second connection while the first has not committed its own', function () {
    Queue::fake();
    $template = Template::factory()->create();

    DB::beginTransaction();
    $first = app(ImportTemplate::class)->handle(Actor::system('package test'), $template, workbookUpload(workbookPath('template-v1.xlsx')));

    // The first start holds the template until it commits. The second waits for it, times out and is told the
    // template is busy; it has stored nothing.
    expect(fn () => onSecondConnection($template, fn (Template $template) => app(ImportTemplate::class)->handle(Actor::system('package test'), $template, workbookUpload(workbookPath('template-v2.xlsx')))))
        ->toThrow(fn (OperationAlreadyRunning $refusal) => expect($refusal->operationId)->toBeNull());

    DB::commit();

    expect(fn () => onSecondConnection($template, fn (Template $template) => app(ImportTemplate::class)->handle(Actor::system('package test'), $template, workbookUpload(workbookPath('template-v2.xlsx')))))
        ->toThrow(fn (OperationAlreadyRunning $refusal) => expect($refusal->operationId)->toBe($first->id))
        ->and(uploadsStored())->toBe(['revisions' => 1, 'media' => 1, 'files' => 1]);
});

it('shows another connection the old content until the import commits, and holds the template against it', function () {
    $template = importedTemplate();
    $oldRevision = $template->current_revision_id;
    $seen = [];

    $visible = fn (): array => [
        'revision' => DB::table('odk_templates')->where('id', $template->id)->value('current_revision_id'),
        'rows' => DB::table('odk_survey_rows')->count(),
        'has n_under5' => DB::table('odk_survey_rows')->where('name', 'n_under5')->exists(),
    ];
    $before = $visible();

    pauseAfterWriting(function () use ($template, $visible, &$seen) {
        // The first connection sees its own writes.
        $seen['writer'] = $visible();

        onSecondConnection($template, function (Template $template) use ($visible, &$seen) {
            $seen['other connection'] = $visible();

            // An owner's change takes the template in share mode: it waits for the import and gives up.
            try {
                DB::transaction(fn () => app(TemplateLock::class)->shared($template));
                $seen['shared lock'] = 'taken';
            } catch (QueryException $exception) {
                $seen['shared lock'] = $exception->errorInfo[1];
            }

            try {
                app(ImportTemplate::class)->handle(Actor::system('package test'), $template, workbookUpload(WorkbookEditor::open(workbookPath('template-v1.xlsx'))->save()));
                $seen['second import'] = 'started';
            } catch (OperationAlreadyRunning $refusal) {
                $seen['second import'] = $refusal->operationId;
            }
        });
    });

    $operation = importWorkbook($template, workbookPath('template-v2.xlsx'));

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($seen['writer']['has n_under5'])->toBeTrue()
        ->and($seen['other connection'])->toBe($before)
        ->and($seen['shared lock'])->toBe(1205)
        ->and($seen['second import'])->toBe($operation->id)
        ->and(onSecondConnection($template, fn () => $visible()))->toBe(['revision' => $operation->context['revision_id'], 'rows' => 26, 'has n_under5' => true])
        ->and($operation->context['revision_id'])->not->toBe($oldRevision)
        ->and(uploadsStored())->toBe(['revisions' => 2, 'media' => 2, 'files' => 2]);
});

it('cannot be taken over while its write is open, even after its run has expired', function () {
    $template = importedTemplate();
    $refusal = null;

    pauseAfterWriting(function () use ($template, &$refusal) {
        test()->travel(20)->minutes();

        // The run looks abandoned, so the early check lets the second request through. It then meets the
        // template lock the open write holds, and is refused without storing anything.
        try {
            onSecondConnection($template, fn (Template $template) => app(ImportTemplate::class)->handle(Actor::system('package test'), $template, workbookUpload(WorkbookEditor::open(workbookPath('template-v1.xlsx'))->save())));
        } catch (OperationAlreadyRunning $exception) {
            $refusal = $exception;
        }
    });

    $first = importWorkbook($template, workbookPath('template-v2.xlsx'));

    expect($refusal)->toBeInstanceOf(OperationAlreadyRunning::class)
        ->and($refusal->operationId)->toBeNull()
        ->and($first->status)->toBe(OperationStatus::Succeeded)
        ->and($template->refresh()->current_revision_id)->toBe($first->context['revision_id'])
        ->and(DB::table('odk_survey_rows')->where('name', 'n_under5')->exists())->toBeTrue()
        ->and(uploadsStored())->toBe(['revisions' => 2, 'media' => 2, 'files' => 2]);

    // The first has committed: the same upload is now accepted, and applied.
    $second = onSecondConnection($template, fn (Template $template) => importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->save()));

    expect($second->status)->toBe(OperationStatus::Succeeded)
        ->and(DB::table('odk_survey_rows')->where('name', 'n_under5')->exists())->toBeFalse();
});
