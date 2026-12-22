<?php

/*
 * C6 design, sections 7 and 11 (L30, L37), across two database connections. The rest of the suite proves a
 * deploy with sequential calls. This file proves what only two connections can: that the build lock is the
 * database's, that one owner's forms converge on one project, and that the snapshot of a deploy contains a
 * change that committed just before it took its locks.
 *
 * It runs outside the suite's wrapping transaction and deletes every row it commits. No threads, no child
 * processes and no sleeps: the second connection acts from inside a hook or a request of the first.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Actions\DeployDraft;
use Stats4sd\OdkLink\Core\Actions\PublishForm;
use Stats4sd\OdkLink\Core\Exceptions\OperationAlreadyRunning;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Support\ProvisioningLock;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;
use Stats4sd\OdkLink\Core\Tests\Support\InterruptedFormBuilder;
use Stats4sd\OdkLink\Core\Tests\Support\WithoutWrappingTransaction;

uses(WithoutWrappingTransaction::class);

beforeEach(function () {
    prepareImports();
    openSecondConnection();
    $this->central = (new FakeOdkCentral)->fake();
    [$this->form, $this->template, $this->team] = buildableForm();

    // The shipped lock, giving up after one second instead of after a request's timeout.
    app()->bind(ProvisioningLock::class, fn () => new class extends ProvisioningLock
    {
        protected function waitSeconds(): int
        {
            return 1;
        }
    });
});

afterEach(fn () => deleteCommittedRows());

/** What a start on the other connection does: the class of what it threw, or the status its run ended with. */
function startFormRunOnSecondConnection(object $test, string $action, ?Form $form = null): string
{
    return onSecondConnection($test->template, function () use ($test, $action, $form) {
        try {
            return app($action)->handle(asSystem(), Form::query()->findOrFail(($form ?? $test->form)->id))->refresh()->status->value;
        } catch (Throwable $thrown) {
            return $thrown::class;
        }
    });
}

it('gives two starts for one form one operation, whichever of deploy and publish comes second', function () {
    $first = queuedFormRun($this->form);

    $second = [startFormRunOnSecondConnection($this, DeployDraft::class), startFormRunOnSecondConnection($this, PublishForm::class)];

    expect($second)->toBe([OperationAlreadyRunning::class, OperationAlreadyRunning::class])
        ->and(Operation::query()->where('subject_id', $this->form->id)->pluck('id')->all())->toBe([$first->id]);
});

it('refuses a start while the job of another is sending the form, and lets the job finish', function () {
    $during = [];
    $this->central->duringNext('POST', '/projects/*/forms', function () use (&$during) {
        $during = [startFormRunOnSecondConnection($this, DeployDraft::class), startFormRunOnSecondConnection($this, PublishForm::class)];
    });

    $operation = expectSucceeded(deploy($this->form));

    expect($during)->toBe([OperationAlreadyRunning::class, OperationAlreadyRunning::class])
        ->and(Operation::query()->where('subject_id', $this->form->id)->pluck('id')->all())->toBe([$operation->id])
        ->and($this->central->requests('POST', '/projects/*/forms'))->toHaveCount(1)
        ->and(startFormRunOnSecondConnection($this, DeployDraft::class))->toBe(OperationStatus::Succeeded->value);
});

it('provisions one project for three forms of one owner, also when a second job starts while the first is creating it', function () {
    $second = Form::factory()->create(['owner_id' => $this->team->id]);
    $third = Form::factory()->create(['owner_id' => $this->team->id]);
    $whileCreating = null;
    $this->central->duringNext('POST', '/projects', function () use (&$whileCreating, $second) {
        $whileCreating = onSecondConnection($this->template, fn () => runFormJob(queuedFormRun(Form::query()->findOrFail($second->id)))->failure_code);
    });

    expectSucceeded(deploy($this->form));
    runFormJob(queuedFormRun($third));

    expect($whileCreating)->toBe('provisioning_busy')
        ->and($this->central->requests('POST', '/projects'))->toHaveCount(1)
        ->and(Project::query()->where('owner_key', $this->team->id)->count())->toBe(1)
        ->and(centralApi()->get('/projects')->json())->toHaveCount(1);
});

it('never shares a build or a version between two forms that are sent one inside the other', function () {
    $other = formOf($this->template);
    clearStale($other);
    $this->central->duringNext('POST', '/projects/*/forms', function () use ($other) {
        expect(startFormRunOnSecondConnection($this, DeployDraft::class, $other))->toBe(OperationStatus::Succeeded->value);
    });

    expectSucceeded(deploy($this->form));

    $builds = FormBuild::query()->orderBy('form_id')->get();

    expect($builds->pluck('form_id')->all())->toBe([$this->form->id, $other->id])
        ->and(draftOnCentral($this->central, $this->form)['version'])->toBe($builds[0]->central_version)
        ->and(draftOnCentral($this->central, $other->refresh())['version'])->toBe($builds[1]->central_version)
        ->and($builds[0]->getMedia(FormBuild::WORKBOOK_COLLECTION)->sole()->id)->not->toBe($builds[1]->getMedia(FormBuild::WORKBOOK_COLLECTION)->sole()->id);
});

// The risk this closes: under REPEATABLE READ a transaction that has made one plain read no longer sees what
// commits afterwards. The snapshot is the first thing its transaction does after the locking read of
// `Operations::write()`, so its view begins once its own locks are held.
it('builds from a change that committed after the building transaction began and before the snapshot took its locks', function () {
    $committedMark = null;
    InterruptedFormBuilder::install(function () use (&$committedMark) {
        expect(DB::transactionLevel())->toBe(1);

        onSecondConnection($this->template, function () {
            setOwnerText(Form::query()->findOrFail($this->form->id), baseRow($this->template, 'region'), 'fr', 'Zone validée entre-temps');
        });

        $committedMark = (array) DB::connection(IMPORT_SECOND_CONNECTION)->table('odk_forms')->where('id', $this->form->id)->first(['stale_since', 'stale_reason']);
    });

    $operation = expectSucceeded(deploy($this->form));
    $build = draftBuildOf($this->form);

    expect($committedMark['stale_reason'])->toBe(MarkFormsStale::OWNER_TEXT)
        ->and(json_encode($build->manifest, JSON_UNESCAPED_UNICODE))->toContain('Zone validée entre-temps')
        ->and($operation->context['consumed_stale']['reason'])->toBe(MarkFormsStale::OWNER_TEXT)
        ->and(staleMarkOf($this->form))->toBe(['since' => null, 'reason' => null])
        ->and(draftOnCentral($this->central, $this->form)['version'])->toBe($build->central_version);
});
