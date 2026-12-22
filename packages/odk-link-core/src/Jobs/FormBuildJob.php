<?php

namespace Stats4sd\OdkLink\Core\Jobs;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Central\ProjectProvisioner;
use Stats4sd\OdkLink\Core\Events\BuildingForm;
use Stats4sd\OdkLink\Core\Exceptions\BuildRefused;
use Stats4sd\OdkLink\Core\Exceptions\DeploymentFailed;
use Stats4sd\OdkLink\Core\Exceptions\OperationSuperseded;
use Stats4sd\OdkLink\Core\Forms\Build\BuildFiles;
use Stats4sd\OdkLink\Core\Forms\Build\BuildSnapshot;
use Stats4sd\OdkLink\Core\Forms\Build\FormBuilder;
use Stats4sd\OdkLink\Core\Forms\DefinitionProblem;
use Stats4sd\OdkLink\Core\Imports\Template\FormModuleSynchroniser;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationHandle;
use Stats4sd\OdkLink\Core\Operations\OperationJob;
use Stats4sd\OdkLink\Core\Operations\Operations;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Support\TemplateLock;
use Throwable;

/**
 * What a deploy and a publish share: everything up to a stored build. The owner's project is ensured on
 * ODK Central, the form is given the modules its template gained, the host is told the form is about to be
 * built, the form is recorded as a build, and the build's files are stored.
 *
 * No transaction is open during a request or a write to the disk. The job carries ids; a retry is a new
 * operation, and what it finds in the builds and on ODK Central is what makes it resume.
 */
abstract class FormBuildJob extends OperationJob
{
    private const int MaxStoredProblems = 200;

    /**
     * Steps 1 to 5 of a deploy. Returns the form as it was when the run began, the snapshot of its build and
     * the run's own row.
     *
     * @return array{0: Form, 1: BuildSnapshot, 2: Operation}
     *
     * @throws BuildRefused `form_invalid` or `build_inputs_changed`
     * @throws DeploymentFailed `form_closed` or `building_form_hook_failed`
     * @throws OperationSuperseded
     */
    protected function build(Operations $operations, OperationHandle $handle): array
    {
        $operations->checkpoint($handle, 'preparing');

        $operation = Operation::query()->findOrFail($this->operationId);
        $form = Form::query()->findOrFail($this->subjectId);

        if ($form->closed_at !== null) {
            throw DeploymentFailed::formClosed();
        }

        app(ProjectProvisioner::class)->ensure($this->owner($form));

        $this->syncModules($operations, $handle, $form);
        $this->tellHost($form);

        $operations->checkpoint($handle, 'building');
        $snapshot = $this->snapshot($operations, $handle, $form, $operation);

        $operations->checkpoint($handle, 'storing_files');
        app(BuildFiles::class)->store($snapshot->build, $snapshot->inputs);

        return [$form, $snapshot, $operation];
    }

    /** The form has every module its template gained, also for an owner that was inactive at the import. */
    private function syncModules(Operations $operations, OperationHandle $handle, Form $form): void
    {
        $operations->write($handle, function () use ($form): void {
            $template = Template::query()->findOrFail($form->template_id);

            app(TemplateLock::class)->shared($template);
            $form->getConnection()->table('odk_forms')->where('id', $form->getKey())->lockForUpdate()->first(['id']);

            $result = app(FormModuleSynchroniser::class)->sync($template, [$form]);
            app(MarkFormsStale::class)->forForms($result->gained, MarkFormsStale::TEMPLATE_IMPORT);
        });
    }

    /**
     * Synchronously, outside any transaction, before the snapshot: a host listener refreshes what it
     * manages for the owner, and the snapshot reads what it wrote.
     */
    private function tellHost(Form $form): void
    {
        try {
            app(Dispatcher::class)->dispatch(new BuildingForm(
                formId: (int) $form->getKey(),
                ownerId: (int) $form->owner_id,
                templateId: (int) $form->template_id,
                operationId: $this->operationId,
            ));
        } catch (Throwable $thrown) {
            throw DeploymentFailed::hookFailed($thrown);
        }
    }

    /**
     * The snapshot is the first thing its transaction does after `Operations::write()` has locked the run's
     * row, which is a locking read. So no plain read comes before the locks the snapshot takes, and the
     * transaction's view of the database begins once they are held: a change that committed while it
     * waited is in the build. Keep it first.
     */
    private function snapshot(Operations $operations, OperationHandle $handle, Form $form, Operation $operation): BuildSnapshot
    {
        try {
            return $operations->write($handle, function () use ($operations, $handle, $form, $operation): BuildSnapshot {
                $snapshot = app(FormBuilder::class)->snapshot($form, $operation->requested_by);

                $operations->checkpoint(
                    $handle,
                    counts: ['warnings' => count($snapshot->warnings), 'reused' => $snapshot->reused ? 1 : 0],
                    context: [
                        'build_id' => (int) $snapshot->build->getKey(),
                        'build_number' => (int) $snapshot->build->number,
                        'reused' => $snapshot->reused,
                        'consumed_stale' => $snapshot->consumedStale,
                        'warnings' => $snapshot->warnings,
                    ],
                );

                return $snapshot;
            });
        } catch (BuildRefused $refused) {
            // The transaction has rolled back: nothing of the snapshot is kept, the mark included. What
            // refused it is kept on the run, which then fails with the refusal's own code.
            $problems = $refused->validation()?->blocking() ?? [];

            $operations->checkpoint($handle, counts: ['problems' => count($problems)], context: [
                'problems' => array_map(
                    fn (DefinitionProblem $problem): array => ['code' => $problem->code->value, 'params' => $problem->params],
                    array_slice($problems, 0, self::MaxStoredProblems),
                ),
            ]);

            throw $refused;
        }
    }

    private function owner(Form $form): ?Model
    {
        return app(ConfiguredModels::class)->formOwnerClass()::query()->find($form->owner_id);
    }
}
