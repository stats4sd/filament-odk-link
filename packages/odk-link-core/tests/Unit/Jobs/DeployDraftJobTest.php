<?php

/*
 * C6 design, section 7.2: the one job of a deploy. The form is built, the build is sent to ODK Central as the
 * form's draft, and only then does the form point at it. Each case names what the fake holds and what the run
 * recorded, and the failures name the code a user is shown.
 */

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Stats4sd\OdkLink\Core\Actions\DeployDraft;
use Stats4sd\OdkLink\Core\Enums\BuildStep;
use Stats4sd\OdkLink\Core\Events\BuildingForm;
use Stats4sd\OdkLink\Core\Events\FormDraftDeployed;
use Stats4sd\OdkLink\Core\Events\FormPublished;
use Stats4sd\OdkLink\Core\Exceptions\BuildRefused;
use Stats4sd\OdkLink\Core\Exceptions\OperationAlreadyRunning;
use Stats4sd\OdkLink\Core\Forms\Build\BuildFiles;
use Stats4sd\OdkLink\Core\Forms\DraftState;
use Stats4sd\OdkLink\Core\Forms\FormState;
use Stats4sd\OdkLink\Core\Forms\FormStatus;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Operations\LockKind;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\Central\WorkerKilled;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

beforeEach(function () {
    prepareImports();
    $this->central = (new FakeOdkCentral)->fake();
    [$this->form, $this->template, $this->team] = buildableForm();
});

/** Marks the form as an owner's edit does, and returns the mark. */
function markedStale(Form $form): array
{
    app(MarkFormsStale::class)->forForms([$form->id], MarkFormsStale::OWNER_TEXT);

    return staleMarkOf($form);
}

it('checkpoints its steps in order and counts what it sent', function () {
    $steps = stepsDuring(function () use (&$operation) {
        $operation = deploy($this->form);
    });

    expectSucceeded($operation);

    expect(array_values(array_unique($steps)))->toBe(['preparing', 'building', 'storing_files', 'uploading', 'attachments', 'reading_schema', 'recording'])
        ->and($operation->counts)->toMatchArray(['attachments_total' => 3, 'attachments_sent' => 3, 'attachments_skipped' => 0, 'warnings' => 0, 'reused' => 0])
        ->and($operation->context)->toMatchArray(['build_id' => draftBuildOf($this->form)->id, 'build_number' => 1, 'reused' => false])
        ->and(Project::query()->where('owner_key', $this->team->id)->count())->toBe(1);
});

it('moves the draft pointer only in the last write', function () {
    $seen = [];
    $lastRequest = '/projects/*/forms/' . $this->form->central_form_id . '/draft';
    $this->central->duringNext('GET', $lastRequest, function () use (&$seen) {
        $seen = [$this->form->refresh()->draft_build_id, FormBuild::query()->sole()->deployed_at, FormState::of($this->form)->status()];
    });

    $operation = expectSucceeded(deploy($this->form));
    $build = FormBuild::query()->sole();

    expect($seen)->toBe([null, null, FormStatus::NeverDeployed])
        ->and($this->form->refresh()->draft_build_id)->toBe($build->id)
        ->and($this->form->published_build_id)->toBeNull()
        ->and($build->deployed_at)->not->toBeNull()
        ->and($build->step)->toBe(BuildStep::SchemaRead)
        ->and(FormState::of($this->form)->status())->toBe(FormStatus::DraftReady)
        ->and($operation->step)->toBe('recording');
});

it('dispatches FormDraftDeployed after the completing transaction commits', function () {
    $seen = [];
    Event::listen(FormDraftDeployed::class, function (FormDraftDeployed $event) use (&$seen) {
        $seen[] = [$event, Operation::query()->findOrFail($event->operationId)->status, Form::query()->findOrFail($event->formId)->draft_build_id];
    });

    $operation = deploy($this->form);
    $build = draftBuildOf($this->form);

    expect($seen)->toHaveCount(1)
        ->and($seen[0][1])->toBe(OperationStatus::Succeeded)
        ->and($seen[0][2])->toBe($build->id)
        ->and((array) $seen[0][0])->toBe([
            'formId' => $this->form->id,
            'ownerId' => $this->team->id,
            'buildId' => $build->id,
            'buildNumber' => 1,
            'operationId' => $operation->id,
            'requestedBy' => null,
            'changed' => true,
            'warnings' => 0,
        ]);
});

it('never dispatches FormDraftDeployed for a run that failed', function () {
    Event::fake([FormDraftDeployed::class]);
    $this->central->rejectUpload($this->form->central_form_id, 'Synthetic conversion error');

    $operation = deploy($this->form);

    expect($operation->status)->toBe(OperationStatus::Failed);
    Event::assertNotDispatched(FormDraftDeployed::class);
});

it('never dispatches FormPublished', function () {
    Event::fake([FormPublished::class]);

    expectSucceeded(deploy($this->form));
    supplyFile($this->template, 'logo.png', 'a newer synthetic logo');
    expectSucceeded(deploy($this->form));

    Event::assertNotDispatched(FormPublished::class);
    expect(versionsOnCentral($this->central, $this->form))->toBe([]);
});

it('leaves the form marked when it is edited after the snapshot', function () {
    markedStale($this->form);
    $this->central->duringNext('POST', '/projects/*/forms', fn () => supplyFile($this->template, 'logo.png', 'a logo changed while the draft was being sent'));

    expectSucceeded(deploy($this->form));

    $state = FormState::of($this->form->refresh());

    expect(staleMarkOf($this->form)['reason'])->toBe(MarkFormsStale::ATTACHMENT)
        ->and($state->draft)->toBe(DraftState::OutOfDate)
        ->and($state->status())->toBe(FormStatus::DraftOutOfDate)
        ->and(draftOnCentral($this->central, $this->form)['attachments']['logo.png'])->toBe(md5('bytes of logo.png'))
        ->and($this->form->draft_build_id)->toBe(FormBuild::query()->sole()->id);
});

it('restores the consumed mark when the run fails, is killed or times out', function (Closure $whileUploading, string $code) {
    $mark = markedStale($this->form);
    $operation = queuedFormRun($this->form);
    $job = formJob($operation);
    $consumed = null;
    $this->central->duringNext('POST', '/projects/*/forms', function () use ($whileUploading, $job, &$consumed) {
        $consumed = staleMarkOf($this->form);
        $whileUploading($this, $job);
    });

    $job->handle(operations());

    expect($consumed)->toBe(['since' => null, 'reason' => null])
        ->and(staleMarkOf($this->form))->toBe($mark)
        ->and($operation->refresh()->status)->toBe(OperationStatus::Failed)
        ->and($operation->failure_code)->toBe($code)
        ->and($this->form->refresh()->draft_build_id)->toBeNull()
        ->and(operations()->active($this->form, LockKind::FormBuild))->toBeNull();
})->with([
    'fails' => [fn (object $test) => $test->central->failNext('POST', '/projects/*/forms/*/draft/attachments/logo.png', 403, 403.1, 'Synthetic refusal'), 'central_forbidden'],
    'is killed' => [fn (object $test, $job) => $job->failed(new RuntimeException('The worker was killed.')), OperationFailure::Unexpected],
    'times out' => [function (object $test) {
        $test->travel(3)->hours();
        operations()->closeExpired();
        $test->travelBack();
    }, OperationFailure::TimedOut],
]);

it('keeps a later mark when it restores the consumed one, so the earliest unbuilt change wins', function () {
    $mark = markedStale($this->form);
    $this->travel(1)->minutes();
    $this->central->rejectUpload($this->form->central_form_id, 'Synthetic conversion error');
    $this->central->duringNext('POST', '/projects/*/forms', fn () => supplyFile($this->template, 'logo.png', 'a logo changed while the draft was being sent'));

    $operation = deploy($this->form);

    expect($operation->status)->toBe(OperationStatus::Failed)
        ->and(staleMarkOf($this->form))->toBe($mark);
});

it('builds from what a BuildingForm listener wrote', function () {
    $heard = [];
    Event::listen(BuildingForm::class, function (BuildingForm $event) use (&$heard) {
        $heard[] = $event;
        setOwnerText(Form::query()->findOrFail($event->formId), baseRow($this->template, 'region'), 'fr', 'Zone écrite par la plateforme');
    });

    $operation = expectSucceeded(deploy($this->form));

    expect($heard)->toHaveCount(1)
        ->and((array) $heard[0])->toBe(['formId' => $this->form->id, 'ownerId' => $this->team->id, 'templateId' => $this->template->id, 'operationId' => $operation->id])
        ->and(json_encode(draftBuildOf($this->form)->manifest, JSON_UNESCAPED_UNICODE))->toContain('Zone écrite par la plateforme');
});

it('fails with building_form_hook_failed when a BuildingForm listener throws, before anything is built or sent', function () {
    Event::listen(BuildingForm::class, fn () => throw new DomainException('The host could not read its own data: synthetic detail.'));
    $mark = markedStale($this->form);

    $operation = deploy($this->form);

    expect($operation->status)->toBe(OperationStatus::Failed)
        ->and($operation->failure_code)->toBe('building_form_hook_failed')
        ->and($operation->errors[0]['exception_class'])->toBe(DomainException::class)
        ->and($operation->errors[0]['detail'])->toContain('synthetic detail')
        ->and(FormBuild::query()->count())->toBe(0)
        ->and(staleMarkOf($this->form))->toBe($mark)
        ->and($this->central->requests('POST', '/projects/*/forms'))->toBe([]);
});

it('fails quietly with owner_inactive when the owner is gone or inactive', function () {
    $operation = queuedFormRun($this->form);
    $this->team->forceFill(['archived_at' => now()])->save();

    $sent = centralRequestsDuring($this->central, function () use (&$operation) {
        $operation = runFormJob($operation);
    });

    expect($operation->status)->toBe(OperationStatus::Failed)
        ->and($operation->failure_code)->toBe(OperationFailure::OwnerInactive)
        ->and($sent)->toBe([])
        ->and(FormBuild::query()->count())->toBe(0)
        ->and(operations()->active($this->form, LockKind::FormBuild))->toBeNull();
});

it('releases the lock when it fails', function () {
    $this->central->failNext('POST', '/projects/*/forms', 503);

    $failed = deploy($this->form);
    $second = deploy($this->form);

    expect($failed->status)->toBe(OperationStatus::Failed)
        ->and($failed->failure_code)->toBe('central_unavailable')
        ->and($second->status)->toBe(OperationStatus::Succeeded)
        ->and(operations()->active($this->form, LockKind::FormBuild))->toBeNull();
});

it("does not let an owner's edit extend or release the lock", function () {
    $seen = [];
    $this->central->duringNext('POST', '/projects/*/forms', function () use (&$seen) {
        $running = operations()->active($this->form, LockKind::FormBuild);
        $deadline = $running->expires_at->toIso8601String();
        $this->travel(5)->minutes();

        setOwnerText($this->form->refresh(), baseRow($this->template, 'region'), 'fr', 'Zone');

        $seen = [
            'deadline unchanged' => $running->refresh()->expires_at->toIso8601String() === $deadline,
            'still held by the same run' => operations()->active($this->form, LockKind::FormBuild)?->id === $running->id,
            'second start' => rescue(fn () => app(DeployDraft::class)->handle(asSystem(), $this->form), fn (Throwable $thrown) => $thrown::class, report: false),
        ];
        $this->travelBack();
    });

    expectSucceeded(deploy($this->form));

    expect($seen)->toBe(['deadline unchanged' => true, 'still held by the same run' => true, 'second start' => OperationAlreadyRunning::class])
        ->and(staleMarkOf($this->form)['reason'])->toBe(MarkFormsStale::OWNER_TEXT);
});

it('keeps the first failure on its own operation and completes on the second run', function () {
    $this->central->dieAfter('POST', '/projects/*/forms');

    $first = deploy($this->form);
    $second = deploy($this->form);

    expect($first->status)->toBe(OperationStatus::Failed)
        ->and($first->errors[0]['exception_class'])->toBe(WorkerKilled::class)
        ->and($first->refresh()->errors)->toHaveCount(1)
        ->and($second->status)->toBe(OperationStatus::Succeeded)
        ->and($second->errors)->toBe([])
        ->and($second->counts['reused'])->toBe(1)
        ->and($this->central->requests('POST', '/projects/*/forms'))->toHaveCount(1)
        ->and($this->central->requests('POST', '/projects/*/forms/*/draft'))->toBe([])
        ->and(FormBuild::query()->count())->toBe(1)
        ->and($this->form->refresh()->draft_build_id)->toBe(FormBuild::query()->sole()->id);
});

it('writes nothing on ODK Central for a form that has not changed, and says so', function () {
    expectSucceeded(deploy($this->form));
    $events = [];
    Event::listen(FormDraftDeployed::class, function (FormDraftDeployed $event) use (&$events) {
        $events[] = $event->changed;
    });

    $sent = centralRequestsDuring($this->central, function () use (&$again) {
        $again = expectSucceeded(deploy($this->form));
    });

    expect(centralWrites($sent))->toBe([])
        ->and($again->counts)->toMatchArray(['reused' => 1, 'attachments_sent' => 0])
        ->and($events)->toBe([false])
        ->and(FormBuild::query()->count())->toBe(1);
});

it('fails with form_invalid and keeps the problems when the form cannot be built', function () {
    $form = formOf(importedTemplate(), Team::factory()->create());
    $mark = staleMarkOf($form);

    $operation = deploy($form);

    expect($operation->status)->toBe(OperationStatus::Failed)
        ->and($operation->failure_code)->toBe(BuildRefused::FORM_INVALID)
        ->and($operation->counts['problems'])->toBe(3)
        ->and(array_unique(array_column($operation->context['problems'], 'code')))->toBe(['attachment_missing'])
        ->and($operation->context['problems'][0])->toHaveKeys(['code', 'params'])
        ->and(FormBuild::query()->where('form_id', $form->id)->count())->toBe(0)
        ->and(staleMarkOf($form))->toBe($mark)
        ->and($this->central->requests('POST', '/projects/*/forms'))->toBe([]);
});

it('fails with build_inputs_changed when a file changed between the snapshot and storing it, and puts the mark back', function () {
    $mark = markedStale($this->form);
    $this->mock(BuildFiles::class, fn ($files) => $files->shouldReceive('store')->once()->andThrow(BuildRefused::inputsChanged('logo.png')));

    $operation = deploy($this->form);

    expect($operation->status)->toBe(OperationStatus::Failed)
        ->and($operation->failure_code)->toBe(BuildRefused::BUILD_INPUTS_CHANGED)
        ->and(staleMarkOf($this->form))->toBe($mark)
        ->and($this->central->requests('POST', '/projects/*/forms'))->toBe([]);
});

it('fails with the code of what ODK Central refused', function (Closure $arrange, string $code) {
    $arrange($this);

    $operation = deploy($this->form);

    expect($operation->status)->toBe(OperationStatus::Failed)
        ->and($operation->failure_code)->toBe($code)
        ->and(OperationFailure::messageFor($code, $operation->errors[0]['params']))->not->toContain('odk-link::')
        ->and($this->form->refresh()->draft_build_id)->toBeNull();
})->with([
    'a workbook it cannot convert' => [fn (object $test) => $test->central->rejectUpload($test->form->central_form_id, 'Synthetic conversion error'), 'form_rejected_by_central'],
    'a file the form does not supply' => [function (object $test) {
        $listing = (string) json_encode([['name' => 'households.csv', 'type' => 'file', 'exists' => false, 'blobExists' => false, 'datasetExists' => false, 'hash' => null]]);
        $test->central->answerNext('GET', '/projects/*/forms/*/draft/attachments', 200, $listing, ['Content-Type' => 'application/json'], times: 2);
    }, 'attachment_not_supplied'],
    'an outage' => [fn (object $test) => $test->central->failNext('POST', '/projects/*/forms', 503), 'central_unavailable'],
]);

it('fails with form_closed when the form was closed between the start and the job, and sends nothing', function () {
    $operation = queuedFormRun($this->form);
    $this->form->forceFill(['closed_at' => now()])->save();

    $operation = runFormJob($operation);

    expect($operation->status)->toBe(OperationStatus::Failed)
        ->and($operation->failure_code)->toBe('form_closed')
        ->and($this->central->requests())->toBe([])
        ->and(FormBuild::query()->count())->toBe(0);
});

it('keeps ODK Central\'s warnings on the run and still deploys', function () {
    $this->central->warnOnUpload($this->form->central_form_id, ['xlsFormWarnings' => ['Synthetic warning'], 'workflowWarnings' => []]);

    $operation = expectSucceeded(deploy($this->form));

    expect($operation->context['central_warnings'])->toBe(['Synthetic warning'])
        ->and(draftOnCentral($this->central, $this->form)['version'])->toBe(draftBuildOf($this->form)->central_version);
});

it('logs one line for a failure and never a draft token', function () {
    expectSucceeded(deploy($this->form));
    $token = draftOnCentral($this->central, $this->form)['draftToken'];
    supplyFile($this->template, 'logo.png', 'a newer synthetic logo');
    $this->central->failNext('POST', '/projects/*/forms/*/draft/attachments/logo.png', 503);
    Log::spy();

    $operation = deploy($this->form);

    expect($operation->status)->toBe(OperationStatus::Failed)
        ->and(json_encode([$operation->errors, $operation->context, draftBuildOf($this->form)->toArray()]))->not->toContain($token);
    Log::shouldHaveReceived('error')->once();
    Log::shouldNotHaveReceived('error', [Mockery::on(fn ($message) => true), Mockery::on(fn ($context) => str_contains((string) json_encode($context), $token))]);
});
