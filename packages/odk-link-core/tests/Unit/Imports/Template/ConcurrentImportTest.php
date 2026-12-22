<?php

/*
 * Proof item "concurrent replacement is refused" and U4, across two database connections (section 11.4).
 * The rest of the suite proves the rules with sequential calls inside one transaction. This file proves what
 * only two connections can: that a second request is refused whatever the interleaving and leaves nothing
 * behind, that nobody sees a half-applied import, and that an import holds the template against every
 * other writer until it commits. The last two tests are the contract of `TemplateLock::shared()`: an action
 * that writes owner content under a template takes it first, so it and an import exclude each other while two
 * owners do not.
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
use Stats4sd\OdkLink\Core\Actions\AddOwnerChoice;
use Stats4sd\OdkLink\Core\Actions\CreateForm;
use Stats4sd\OdkLink\Core\Actions\ImportTemplate;
use Stats4sd\OdkLink\Core\Actions\SyncFormWithTemplate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\OperationAlreadyRunning;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Support\TemplateLock;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\WithoutWrappingTransaction;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

uses(WithoutWrappingTransaction::class);

beforeEach(function () {
    openSecondConnection();
    prepareImports();
});

afterEach(fn () => deleteCommittedRows());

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

it('makes every writer of owner content under the template wait for the import, and gives them the new modules after it', function () {
    $template = importedTemplate();
    $team = Team::factory()->create();
    $otherTeam = Team::factory()->create();
    $form = app(CreateForm::class)->handle(Actor::system('package test'), $template, $team);
    $seen = [];

    // Each of these takes the template's shared lock first. The import holds it exclusively until it commits,
    // so each waits its one second and gives up, having written nothing.
    $attempt = function (Closure $write): int | string {
        try {
            $write();

            return 'written';
        } catch (QueryException $exception) {
            return $exception->errorInfo[1];
        }
    };

    pauseAfterWriting(function () use ($template, $form, $otherTeam, $attempt, &$seen) {
        onSecondConnection($template, function (Template $template) use ($form, $otherTeam, $attempt, &$seen) {
            $seen['create form'] = $attempt(fn () => app(CreateForm::class)->handle(Actor::system('package test'), $template, Team::query()->findOrFail($otherTeam->id)));
            $seen['sync form'] = $attempt(fn () => app(SyncFormWithTemplate::class)->handle(Actor::system('package test'), Form::query()->findOrFail($form->id)));
            $seen['forms'] = DB::table('odk_forms')->count();
            $seen['selections'] = DB::table('odk_form_modules')->count();
        });
    });

    $operation = importWorkbook($template, workbookPath('template-v2.xlsx'));

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($seen)->toBe(['create form' => 1205, 'sync form' => 1205, 'forms' => 1, 'selections' => 4])
        ->and(selectionsOf($form))->toBe(['household', 'assets', 'crops', 'livelihoods', 'closing']);

    // The import has committed: the same request now goes through, and is seeded from the new revision.
    $late = onSecondConnection($template, fn (Template $template) => app(CreateForm::class)->handle(Actor::system('package test'), $template, Team::query()->findOrFail($otherTeam->id)));

    expect(selectionsOf($late))->toBe(['household', 'assets', 'crops', 'livelihoods', 'closing'])
        ->and(DB::table('odk_forms')->count())->toBe(2);
});

it('lets two owners\' forms be made at the same time, and makes an import wait for them', function () {
    $template = importedTemplate();
    $team = Team::factory()->create();
    $otherTeam = Team::factory()->create();
    $seen = [];

    // A stand-in for the lock that, once it holds the shared lock for the first request, lets a second request
    // and an import try theirs.
    app()->instance(TemplateLock::class, new class($seen, $otherTeam) extends TemplateLock
    {
        private bool $raced = false;

        public function __construct(private array &$seen, private Team $otherTeam) {}

        public function shared(Template $template): void
        {
            parent::shared($template);

            if ($this->raced) {
                return;
            }

            $this->raced = true;

            onSecondConnection($template, function (Template $template) {
                $this->seen['other owner'] = app(CreateForm::class)->handle(Actor::system('package test'), $template, Team::query()->findOrFail($this->otherTeam->id))->owner_id;

                try {
                    app(ImportTemplate::class)->handle(Actor::system('package test'), $template, workbookUpload(workbookPath('template-v2.xlsx')));
                    $this->seen['import'] = 'started';
                } catch (OperationAlreadyRunning $refusal) {
                    $this->seen['import'] = 'refused';
                }
            });
        }
    });

    $form = app(CreateForm::class)->handle(Actor::system('package test'), $template, $team);

    expect($seen)->toBe(['other owner' => $otherTeam->id, 'import' => 'refused'])
        ->and($form->owner_id)->toBe($team->id)
        ->and(DB::table('odk_forms')->count())->toBe(2)
        ->and(uploadsStored())->toBe(['revisions' => 1, 'media' => 1, 'files' => 1]);
});

it('makes an owner\'s change to its form wait for a running import, and lets it through once the import commits', function () {
    $template = importedTemplate();
    $team = Team::factory()->create();
    $form = app(CreateForm::class)->handle(Actor::system('package test'), $template, $team);
    $list = baseList($template, 'crop_list');
    DB::table('odk_choice_lists')->where('id', $list->id)->update(['owners_may_add' => true]);
    $seen = [];

    $addChoice = fn (Template $template) => app(AddOwnerChoice::class)->handle(
        Actor::system('package test'),
        Form::query()->findOrFail($form->id),
        ChoiceList::query()->findOrFail($list->id),
        'fonio',
    );

    // The owner's change takes the template's shared lock first, which the import holds exclusively.
    pauseAfterWriting(function () use ($template, $addChoice, &$seen) {
        onSecondConnection($template, function (Template $template) use ($addChoice, &$seen) {
            try {
                $addChoice($template);
                $seen['add choice'] = 'written';
            } catch (QueryException $exception) {
                $seen['add choice'] = $exception->errorInfo[1];
            }

            $seen['owner choices'] = DB::table('odk_choices')->whereNotNull('owner_id')->count();
        });
    });

    $operation = importWorkbook($template, workbookPath('template-v2.xlsx'));

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($seen)->toBe(['add choice' => 1205, 'owner choices' => 0]);

    $choice = onSecondConnection($template, $addChoice);

    expect($choice->name)->toBe('fonio')
        ->and(DB::table('odk_choices')->whereNotNull('owner_id')->count())->toBe(1);
});
