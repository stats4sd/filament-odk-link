<?php

namespace Stats4sd\OdkLink\Core\Central;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use LogicException;
use Stats4sd\OdkLink\Core\Enums\AppUserScope;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\ProvisioningRefused;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Support\ProvisioningLock;

/**
 * The one place an app user is assigned to a form on ODK Central, or the assignment is removed. The rows of
 * `odk_app_user_forms` are what the platform wants; `sync()` makes ODK Central agree with them for one form.
 *
 * Only a published form is assigned: before that the rows are the recorded intent. The role is always
 * `app-user` on the form, never a role on the project.
 *
 * It decides nothing about who is asking. It reads ODK Central first and writes only the difference, so
 * calling it again after any failure is the repair. It must not be called inside a database transaction:
 * requests are made, under the owner's provisioning lock.
 */
class FormAccess
{
    public function __construct(private ProvisioningLock $lock) {}

    /**
     * @throws OwnerInactive
     * @throws MissingPrecondition ODK Central is not configured
     * @throws ProvisioningRefused `provisioning_busy`
     * @throws CentralRequestFailed
     */
    public function sync(Form $form): FormAccessResult
    {
        if ($form->published_build_id === null) {
            return FormAccessResult::notPublished();
        }

        $owner = $form->owner;

        if ($owner !== null && ! $owner->isActiveOwner()) {
            throw OwnerInactive::for($owner->ownerName());
        }

        $project = $this->projectOf($form);

        return $this->lock->hold($form->owner_id, fn (): FormAccessResult => $this->reconcile($form, $project));
    }

    /**
     * Takes one form away from an app user: the assignment on ODK Central first, when there can be one, then
     * the row. In the other order a failure would leave access on ODK Central that the platform no longer shows.
     *
     * @throws MissingPrecondition ODK Central is not configured
     * @throws ProvisioningRefused `provisioning_busy`
     * @throws CentralRequestFailed
     */
    public function withdraw(AppUser $appUser, Form $form): void
    {
        $this->lock->hold($form->owner_id, function () use ($appUser, $form): void {
            if ($form->published_build_id !== null && $appUser->central_id !== null) {
                $this->assignments()->unassign((int) $this->projectOf($form)->central_project_id, $form->central_form_id, (int) $appUser->central_id);
            }

            $this->database()->table('odk_app_user_forms')
                ->where('app_user_id', $appUser->getKey())
                ->where('form_id', $form->getKey())
                ->delete();
        });
    }

    private function reconcile(Form $form, Project $project): FormAccessResult
    {
        $centralProjectId = (int) $project->central_project_id;

        $this->includeSharedAppUser($form, $project);

        $wanted = $this->database()->table('odk_app_user_forms as access')
            ->join('odk_app_users as app_user', 'app_user.id', '=', 'access.app_user_id')
            ->where('access.form_id', $form->getKey())
            ->where('app_user.project_id', $project->getKey())
            ->whereNull('app_user.revoked_at')
            ->whereNotNull('app_user.central_id')
            ->whereNotNull('app_user.token')
            ->orderBy('app_user.central_id')
            ->get(['access.id', 'app_user.central_id', 'access.central_assigned_at']);

        $assignments = $this->assignments();
        $actual = $assignments->appUsersOf($centralProjectId, $form->central_form_id);
        $assigned = [];

        foreach ($wanted as $access) {
            $actorId = (int) $access->central_id;

            if (! in_array($actorId, $actual, true)) {
                $assignments->assign($centralProjectId, $form->central_form_id, $actorId);
                $assigned[] = $actorId;
            }

            if ($access->central_assigned_at === null) {
                $this->stamp((int) $access->id);
            }
        }

        $wantedActors = $wanted->map(fn (object $access): int => (int) $access->central_id)->all();
        $known = $this->database()->table('odk_app_users')
            ->where('project_id', $project->getKey())
            ->whereNotNull('central_id')
            ->pluck('central_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $unassigned = [];
        $unknown = [];

        foreach (array_diff($actual, $wantedActors) as $actorId) {
            if (! in_array($actorId, $known, true)) {
                $unknown[] = $actorId;

                continue;
            }

            $assignments->unassign($centralProjectId, $form->central_form_id, $actorId);
            $unassigned[] = $actorId;
        }

        if ($unknown !== []) {
            Log::warning('A form on ODK Central is assigned to an app user the platform does not know. It is left as it is.', [
                'form_id' => $form->getKey(),
                'central_project_id' => $centralProjectId,
                'actors' => $unknown,
            ]);
        }

        return new FormAccessResult(true, $assigned, $unassigned, $unknown);
    }

    /** The shared app user reaches every form of its owner, a form made after it included. */
    private function includeSharedAppUser(Form $form, Project $project): void
    {
        $shared = $this->database()->table('odk_app_users')
            ->where('project_id', $project->getKey())
            ->where('scope', AppUserScope::Owner->value)
            ->whereNull('revoked_at')
            ->value('id');

        if ($shared === null) {
            return;
        }

        $now = now();

        $this->database()->table('odk_app_user_forms')->insertOrIgnore([
            'app_user_id' => $shared,
            'form_id' => $form->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** The update names the state it expects, so a stamp is written once and never moved. */
    private function stamp(int $accessId): void
    {
        $now = now();

        $this->database()->table('odk_app_user_forms')
            ->where('id', $accessId)
            ->whereNull('central_assigned_at')
            ->update(['central_assigned_at' => $now, 'updated_at' => $now]);
    }

    /** A published form was sent to its owner's project, so that project is recorded. */
    private function projectOf(Form $form): Project
    {
        $project = Project::query()->where('owner_key', $form->owner_id)->first();

        if ($project?->central_project_id === null) {
            throw new LogicException('A published form has no project on ODK Central.');
        }

        return $project;
    }

    private function database(): ConnectionInterface
    {
        return (new Form)->getConnection();
    }

    /** Resolved when a request is about to be made: building the client needs a configured connection. */
    private function assignments(): AssignmentsEndpoint
    {
        return app(AssignmentsEndpoint::class);
    }
}
