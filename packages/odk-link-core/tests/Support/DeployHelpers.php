<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Stats4sd\OdkLink\Core\Actions\DeployDraft;
use Stats4sd\OdkLink\Core\Actions\PublishForm;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\DraftDeployer;
use Stats4sd\OdkLink\Core\Central\ProjectProvisioner;
use Stats4sd\OdkLink\Core\Forms\Build\BuildFiles;
use Stats4sd\OdkLink\Core\Jobs\DeployDraftJob;
use Stats4sd\OdkLink\Core\Jobs\PublishFormJob;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;
use Stats4sd\OdkLink\Core\Operations\OperationHandle;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

/** Deploys the form as the system. The queue is synchronous, so the returned operation has finished. */
function deploy(Form $form): Operation
{
    return app(DeployDraft::class)->handle(asSystem(), $form->refresh())->refresh();
}

/** Publishes the form as the system. The queue is synchronous, so the returned operation has finished. */
function publish(Form $form): Operation
{
    return app(PublishForm::class)->handle(asSystem(), $form->refresh())->refresh();
}

/** The id of the owner's project on ODK Central. */
function centralProjectOf(Form $form): int
{
    return (int) Project::query()->where('owner_key', $form->owner_id)->sole()->central_project_id;
}

function draftBuildOf(Form $form): ?FormBuild
{
    return FormBuild::query()->find($form->refresh()->draft_build_id);
}

function publishedBuildOf(Form $form): ?FormBuild
{
    return FormBuild::query()->find($form->refresh()->published_build_id);
}

/**
 * The form's draft as the fake holds it.
 *
 * @return ?array{version: string, workbook: ?string, draftToken: string, attachments: array<string, ?string>}
 */
function draftOnCentral(FakeOdkCentral $central, Form $form): ?array
{
    return $central->draftOf(centralProjectOf($form), $form->central_form_id);
}

/** @return list<string> The versions the fake has published for the form, oldest first. */
function versionsOnCentral(FakeOdkCentral $central, Form $form): array
{
    return $central->versionsOf(centralProjectOf($form), $form->central_form_id);
}

/**
 * The requests that write to ODK Central among these.
 *
 * @param  list<string>  $requests
 * @return list<string>
 */
function centralWrites(array $requests): array
{
    return array_values(array_filter($requests, fn (string $request): bool => ! str_starts_with($request, 'GET ')));
}

function expectSucceeded(Operation $operation): Operation
{
    expect($operation->status)->toBe(OperationStatus::Succeeded, (string) json_encode($operation->errors));

    return $operation;
}

/**
 * A stored build of the form, with the owner's project on ODK Central, as a job has it just before it
 * sends anything.
 */
function buildReadyToSend(Form $form): FormBuild
{
    app(ProjectProvisioner::class)->ensure(Team::query()->findOrFail($form->owner_id));

    $snapshot = snapshotOf($form);
    app(BuildFiles::class)->store($snapshot->build, $snapshot->inputs);

    return $snapshot->build;
}

/**
 * Sends the build as the form's draft under a run of its own, outside any job, and closes the run: succeeded,
 * or failed when the deployer threw, which is then rethrown. Returns the run's handle.
 */
function sendDraft(FormBuild $build): OperationHandle
{
    $handle = claimedOperation(OperationType::Deploy, Form::query()->findOrFail($build->form_id));

    try {
        app(DraftDeployer::class)->deploy($build, $handle);
    } catch (Throwable $thrown) {
        operations()->fail($handle, OperationFailure::fromThrowable($thrown));

        throw $thrown;
    }

    operations()->write($handle, fn () => operations()->complete($handle));

    return $handle;
}

/** Queues a deploy or a publish of the form as the system, without running its job. */
function queuedFormRun(Form $form, OperationType $type = OperationType::Deploy, ?Actor $by = null): Operation
{
    Queue::fake();

    $action = $type === OperationType::Publish ? app(PublishForm::class) : app(DeployDraft::class);

    return $action->handle($by ?? asSystem(), $form->refresh());
}

/** The job of a queued deploy or publish. */
function formJob(Operation $operation): DeployDraftJob | PublishFormJob
{
    return $operation->type === OperationType::Publish ? PublishFormJob::for($operation) : DeployDraftJob::for($operation);
}

/** Runs the job of a queued deploy or publish, as a worker would. */
function runFormJob(Operation $operation): Operation
{
    formJob($operation)->handle(operations());

    return $operation->refresh();
}

/**
 * The steps the runs checkpoint while the closure works, in order.
 *
 * @return list<string>
 */
function stepsDuring(Closure $work): array
{
    $steps = [];

    DB::listen(function (QueryExecuted $query) use (&$steps) {
        if (str_contains($query->sql, 'odk_operations') && str_contains($query->sql, 'step = ?')) {
            $steps[] = $query->bindings[2];
        }
    });

    $work();

    return $steps;
}

/** @return array{since: ?string, reason: ?string} The form's stale mark as stored. */
function staleMarkOf(Form $form): array
{
    $row = DB::table('odk_forms')->where('id', $form->getKey())->first(['stale_since', 'stale_reason']);

    return ['since' => $row->stale_since, 'reason' => $row->stale_reason];
}

/**
 * The forms the operations are for, in order.
 *
 * @param  list<Operation>  $operations
 * @return list<int>
 */
function formsStarted(array $operations): array
{
    return array_map(fn (Operation $operation): int => $operation->subject_id, $operations);
}
