<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Illuminate\Support\Facades\Crypt;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\CentralConnection;
use Stats4sd\OdkLink\Core\Central\DraftCredential;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\DeployRefused;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Forms\FormState;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Project;
use Throwable;

/**
 * Reads what a device needs to try a form's draft: the server address that carries the draft token, and the
 * settings ODK Collect takes from a QR code. This is the only way a draft token leaves a build.
 *
 * It asks nothing of ODK Central. A test address is given only for a current draft of an open form:
 * `forms.deploy` with view access at the owner's scope.
 */
class ReadDraftCredential
{
    public function __construct(private AccessGate $gate) {}

    /**
     * @throws AccessDenied
     * @throws OwnerMismatch the form is gone
     * @throws DeployRefused `draft_not_current` when the form has no draft, its draft is out of date, or it is closed
     * @throws MissingPrecondition ODK Central is not configured
     */
    public function handle(Actor $by, Form $form): DraftCredential
    {
        $form = Form::query()->find($form->getKey()) ?? throw OwnerMismatch::forgedOwner();

        $this->gate->authorize($by, Ability::FormsDeploy, Access::View, $form);

        if (! FormState::of($form)->canTestDraft()) {
            throw DeployRefused::because(DeployRefused::DraftNotCurrent);
        }

        $project = Project::query()->where('owner_key', $form->owner_id)->value('central_project_id');
        $draftToken = $this->draftTokenOf($form);

        if ($project === null || $draftToken === null) {
            throw DeployRefused::because(DeployRefused::DraftNotCurrent);
        }

        return new DraftCredential(CentralConnection::required()->url, $draftToken, (int) $project, $form->central_form_id, $form->title);
    }

    /** Null when the draft build holds no token this installation can read. */
    private function draftTokenOf(Form $form): ?string
    {
        $stored = FormBuild::query()->whereKey($form->draft_build_id)->first(['id', 'progress'])?->progress['draft_token'] ?? null;

        if (! is_string($stored)) {
            return null;
        }

        try {
            return Crypt::decryptString($stored);
        } catch (Throwable) {
            return null;
        }
    }
}
