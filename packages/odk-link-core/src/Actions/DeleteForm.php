<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Illuminate\Support\Facades\Log;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\FormsEndpoint;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpact;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpactBuilder;
use Stats4sd\OdkLink\Core\Deletion\OwnerTemplateContent;
use Stats4sd\OdkLink\Core\Deletion\StoredMedia;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\DeletionRefused;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Operations\Redactor;
use Throwable;

/**
 * Deletes a form that has no submissions, with its builds, module selection, app-user assignments, finished
 * operations and stored files. An owner has one form per template (D3), so the owner's content under that
 * template goes with it: the owner's modules, variants, lists, choices, hidden choices, text and mappings.
 *
 * The ability is `forms.delete` at owner scope.
 *
 * A form that was sent to ODK Central is deleted there too, in this order (P17): ODK Central is asked how
 * many submissions it holds, and one is enough to refuse, because a submission that has not been pulled yet
 * is as real as a stored one; then the local delete; and only once that has committed, the delete on ODK
 * Central. A form with no build was never sent, and no request is made for it.
 *
 * When the delete on ODK Central fails after the local commit, the local deletion stands: the failure is
 * logged with the project and form ids (`form_left_on_central`), and a form made again for the owner under
 * the same id adopts what is there.
 */
class DeleteForm
{
    public function __construct(private AccessGate $gate, private Redactor $redactor) {}

    /**
     * @return DeletionImpact What was removed.
     *
     * @throws AccessDenied|OwnerInactive when the gate refuses the actor
     * @throws DeletionRefused when a blocker remains, `submissions_on_central` included; nothing is removed
     * @throws CentralRequestFailed|MissingPrecondition when ODK Central cannot be asked about a form it was sent; nothing is removed
     */
    public function handle(Actor $by, Form $form): DeletionImpact
    {
        $this->gate->authorize($by, Ability::FormsDelete, Access::Change, $form);

        $database = $form->getConnection();
        $sentTo = $this->centralProjectOf($form);

        if ($sentTo !== null) {
            $this->refuseWhileCentralHoldsSubmissions($form, $sentTo);
        }

        $impact = $database->transaction(function () use ($form, $database): DeletionImpact {
            // A submission being stored waits on this lock and then fails on its foreign key.
            $database->table('odk_forms')->where('id', $form->getKey())->lockForUpdate()->first(['id']);

            $impact = $form->deletionImpact();

            if (! $impact->canDelete()) {
                throw DeletionRefused::because($impact);
            }

            $content = OwnerTemplateContent::of($form);

            // The draft and published builds are referenced by the form itself.
            $database->table('odk_forms')->where('id', $form->getKey())->update(['draft_build_id' => null, 'published_build_id' => null]);

            StoredMedia::remove($content->media(), $database);

            // Children first: each statement only removes rows nothing left still references.
            $content->texts()->delete();
            $content->hiddenChoices()->delete();
            $content->formModules()->delete();
            $content->appUserForms()->delete();
            $content->surveyRows()->delete();
            $content->variants()->delete();
            $content->modules()->delete();
            $content->choices()->delete();
            $content->choiceLists()->delete();
            $content->dataMappings()->delete();
            $content->builds()->delete();
            $content->operations()->delete();

            $form->delete();

            return $impact;
        });

        if ($sentTo !== null) {
            // After the outermost commit, never before: a local delete that rolls back must leave the form on ODK Central.
            $database->afterCommit(fn () => $this->deleteOnCentral($sentTo, $form->central_form_id, (int) $form->getKey()));
        }

        return $impact;
    }

    /** The owner's project on ODK Central when the form has a build, so may have been sent there. */
    private function centralProjectOf(Form $form): ?int
    {
        if (! OwnerTemplateContent::of($form)->builds()->exists()) {
            return null;
        }

        $project = Project::query()->where('owner_key', $form->owner_id)->value('central_project_id');

        return $project === null ? null : (int) $project;
    }

    private function refuseWhileCentralHoldsSubmissions(Form $form, int $centralProjectId): void
    {
        $held = (int) app(FormsEndpoint::class)->submissionCount($centralProjectId, $form->central_form_id);

        if ($held > 0) {
            throw DeletionRefused::because(
                DeletionImpactBuilder::for($form, $form->title)->block('submissions_on_central', $held, [$form->owner_id])->build(),
            );
        }
    }

    private function deleteOnCentral(int $centralProjectId, string $xmlFormId, int $formId): void
    {
        try {
            app(FormsEndpoint::class)->delete($centralProjectId, $xmlFormId);
        } catch (Throwable $exception) {
            Log::error('A form was deleted here and could not be deleted on ODK Central (form_left_on_central).', [
                'form_id' => $formId,
                'central_project_id' => $centralProjectId,
                'central_form_id' => $xmlFormId,
                'exception_class' => $exception::class,
                'detail' => $this->redactor->exception($exception),
            ]);
        }
    }
}
