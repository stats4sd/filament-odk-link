<?php

namespace Stats4sd\OdkLink\Core\Jobs;

use Stats4sd\OdkLink\Core\Central\DraftDeployer;
use Stats4sd\OdkLink\Core\Central\FormAccess;
use Stats4sd\OdkLink\Core\Central\FormPublisher;
use Stats4sd\OdkLink\Core\Enums\BuildStep;
use Stats4sd\OdkLink\Core\Events\FormPublished;
use Stats4sd\OdkLink\Core\Forms\Build\BuildProgress;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Operations\OperationHandle;
use Stats4sd\OdkLink\Core\Operations\Operations;

/**
 * The one job of a publish. The form is built as for a deploy; when its build is not what is live, the build
 * is sent as the draft and published under its own version. Then the live build is recorded, the form's app
 * users are given access, and a draft of the published version is made again, so the form can still be
 * tested.
 *
 * Each of those steps reads ODK Central first, so a publish of a form that has not changed makes no version
 * and writes nothing there, and a run that died half-way is finished by the next one. `FormPublished` is
 * dispatched once, by the run that completes the last step.
 */
class PublishFormJob extends FormBuildJob
{
    public static function for(Operation $operation): self
    {
        return new self($operation->id, $operation->subject_type, $operation->subject_id, $operation->owner_id);
    }

    protected function run(OperationHandle $handle): void
    {
        $operations = app(Operations::class);
        $progress = app(BuildProgress::class);
        $deployer = app(DraftDeployer::class);
        $publisher = app(FormPublisher::class);

        [$form, $snapshot, $operation] = $this->build($operations, $handle);
        $build = $snapshot->build;
        $previousBuildId = $form->published_build_id === null ? null : (int) $form->published_build_id;
        $draftRefreshed = false;

        $operations->checkpoint($handle, 'publishing');

        if (! $publisher->isLive($build)) {
            $deployer->deploy($build, $handle);
            $operations->checkpoint($handle, 'publishing');

            $draftRefreshed = $operations->write($handle, fn (): bool => $this->pointDraftAt($form, $build, $progress));

            $publisher->publish($build);
        }

        // Recorded as soon as it is live, so a pull matches its version even if the steps below fail.
        $operations->write($handle, function () use ($form, $build, $progress): void {
            if ($build->published_at === null) {
                $progress->recordPublished($build);
            }

            if ($build->step->isBefore(BuildStep::Published)) {
                $progress->reach($build, BuildStep::Published);
            }

            $form->getConnection()->table('odk_forms')
                ->where('id', $form->getKey())
                ->where(fn ($query) => $query->whereNull('published_build_id')->orWhere('published_build_id', '!=', $build->getKey()))
                ->update(['published_build_id' => $build->getKey(), 'updated_at' => now()]);
        });

        $operations->checkpoint($handle, 'granting_access');
        $access = app(FormAccess::class)->sync(Form::query()->findOrFail($form->getKey()));

        if ($build->step->isBefore(BuildStep::AccessGranted) || $access->changed()) {
            $progress->reach($build, BuildStep::AccessGranted, ['access' => [
                'assigned' => $access->assigned,
                'unassigned' => $access->unassigned,
                'unknown' => $access->unknown,
                'at' => now()->toIso8601String(),
            ]]);
        }

        $operations->checkpoint($handle, 'restoring_draft');
        $deployer->restoreAfterPublish($build, $handle);

        $completes = $build->step->isBefore(BuildStep::DraftRestored);

        if ($completes) {
            $progress->reach($build, BuildStep::DraftRestored);
        }

        $operations->checkpoint($handle, 'recording');

        $operations->write($handle, function () use ($operations, $handle, $form, $snapshot, $build, $operation, $progress, $completes, $previousBuildId, $draftRefreshed): void {
            // ODK Central's draft is now a copy of what is live, so the form's draft is this build too.
            $this->pointDraftAt($form, $build, $progress);

            $event = $completes ? new FormPublished(
                formId: (int) $form->getKey(),
                ownerId: (int) $form->owner_id,
                buildId: (int) $build->getKey(),
                centralVersion: $build->central_version,
                previousBuildId: $previousBuildId === (int) $build->getKey() ? null : $previousBuildId,
                operationId: $this->operationId,
                requestedBy: $operation->requested_by,
                draftRefreshed: $draftRefreshed,
            ) : null;

            $operations->complete($handle, $event, ['reused' => $snapshot->reused ? 1 : 0, 'unchanged' => $completes ? 0 : 1]);
        });
    }

    /** Makes the build the form's draft. Returns whether the pointer moved. Inside a transaction. */
    private function pointDraftAt(Form $form, FormBuild $build, BuildProgress $progress): bool
    {
        $connection = $form->getConnection();
        $current = $connection->table('odk_forms')->where('id', $form->getKey())->lockForUpdate()->value('draft_build_id');

        if ($build->deployed_at === null) {
            $progress->recordDeployed($build);
        }

        if ($current !== null && (int) $current === (int) $build->getKey()) {
            return false;
        }

        $connection->table('odk_forms')->where('id', $form->getKey())->update(['draft_build_id' => $build->getKey(), 'updated_at' => now()]);

        return true;
    }
}
