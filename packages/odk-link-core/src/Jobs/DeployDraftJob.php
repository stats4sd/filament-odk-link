<?php

namespace Stats4sd\OdkLink\Core\Jobs;

use Stats4sd\OdkLink\Core\Central\DraftDeployer;
use Stats4sd\OdkLink\Core\Events\FormDraftDeployed;
use Stats4sd\OdkLink\Core\Forms\Build\BuildProgress;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Operations\OperationHandle;
use Stats4sd\OdkLink\Core\Operations\Operations;

/**
 * The one job of a deploy: the form is built, the build is sent to ODK Central as the form's draft, and only
 * then does the form point at it. Until that last write commits the form shows its previous draft.
 *
 * An edit made while the job runs is not in this draft: the workbook comes from the build. The edit marks
 * the form after the snapshot took the earlier mark, and nothing here clears a mark, so the form reads as
 * out of date when the deploy finishes. Nothing is ever published here.
 */
class DeployDraftJob extends FormBuildJob
{
    public static function for(Operation $operation): self
    {
        return new self($operation->id, $operation->subject_type, $operation->subject_id, $operation->owner_id);
    }

    protected function run(OperationHandle $handle): void
    {
        $operations = app(Operations::class);

        [$form, $snapshot, $operation] = $this->build($operations, $handle);
        $build = $snapshot->build;

        app(DraftDeployer::class)->deploy($build, $handle);

        $operations->checkpoint($handle, 'recording');

        $operations->write($handle, function () use ($operations, $handle, $form, $snapshot, $build, $operation): void {
            $connection = $form->getConnection();
            $previous = $connection->table('odk_forms')->where('id', $form->getKey())->lockForUpdate()->value('draft_build_id');
            $changed = $previous === null || (int) $previous !== (int) $build->getKey();

            if ($build->deployed_at === null) {
                app(BuildProgress::class)->recordDeployed($build);
            }

            if ($changed) {
                $connection->table('odk_forms')->where('id', $form->getKey())->update(['draft_build_id' => $build->getKey(), 'updated_at' => now()]);
            }

            $operations->complete($handle, new FormDraftDeployed(
                formId: (int) $form->getKey(),
                ownerId: (int) $form->owner_id,
                buildId: (int) $build->getKey(),
                buildNumber: (int) $build->number,
                operationId: $this->operationId,
                requestedBy: $operation->requested_by,
                changed: $changed,
                warnings: count($snapshot->warnings),
            ), ['reused' => $snapshot->reused ? 1 : 0]);
        });
    }
}
