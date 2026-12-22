<?php

namespace Stats4sd\OdkLink\Core\Central;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use LogicException;
use SensitiveParameter;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Enums\AppUserScope;
use Stats4sd\OdkLink\Core\Exceptions\AppUserRefused;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\ProvisioningRefused;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;
use Stats4sd\OdkLink\Core\Support\ProvisioningLock;

/**
 * Gives an owner its app users on ODK Central: the one shared app user of its project, and an app user per
 * enumerator. Like the project provisioner it is an "ensure": it reads ODK Central first and writes only what
 * is missing, so calling it again after any failure is the repair.
 *
 * A row with no `central_id` is unfinished. An app user that ODK Central made and this installation did not
 * record is found again by its display name among the app users no row holds, which is why a display name
 * is unique among the live app users of a project.
 *
 * It decides nothing about who is asking: the actions authorise. It does refuse an inactive owner itself.
 * Everything runs under the owner's provisioning lock, each local write is one statement or one short
 * transaction, and no transaction is open during a request. An app user is never given a role on the
 * project: it reaches a form only through `FormAccess`.
 *
 * The token is stored through the model's `encrypted` cast and never logged.
 */
class AppUserProvisioner
{
    public function __construct(
        private ConfiguredModels $models,
        private ProjectProvisioner $projects,
        private ProvisioningLock $lock,
        private FormAccess $access,
    ) {}

    /**
     * The live shared app user of the owner's project, created or repaired, with a row for every form of the
     * owner. One that was revoked on ODK Central by hand is replaced.
     *
     * @throws MissingPrecondition ODK Central is not configured
     * @throws OwnerInactive
     * @throws ProvisioningRefused
     * @throws CentralRequestFailed
     */
    public function shared(Model $owner): AppUser
    {
        $owner = $this->activeOwner($owner);

        return $this->lock->hold((int) $owner->getKey(), function () use ($owner): AppUser {
            $project = $this->projects->ensure($owner);
            $appUser = $this->finish($project, $this->sharedRow($project));

            if ($appUser === null) {
                // ODK Central no longer has the app user that was recorded: a new one takes its place.
                $appUser = $this->finish($project, $this->sharedRow($project))
                    ?? throw new LogicException('The shared app user could not be replaced.');
            }

            $this->giveForms($appUser, Form::query()->where('owner_id', $owner->getKey())->get());

            return $appUser;
        });
    }

    /**
     * A new app user for one enumerator, with rows for the given forms only. A live unfinished row with the
     * name is resumed, so a call that failed part-way can simply be made again.
     *
     * @param  string  $displayName  Already trimmed and checked for length by the caller.
     * @param  iterable<Form>  $forms  Forms of this owner: the caller has checked that.
     *
     * @throws AppUserRefused `display_name_taken`
     * @throws MissingPrecondition ODK Central is not configured
     * @throws OwnerInactive
     * @throws ProvisioningRefused
     * @throws CentralRequestFailed
     */
    public function enumerator(Model $owner, string $displayName, iterable $forms): AppUser
    {
        $owner = $this->activeOwner($owner);

        return $this->lock->hold((int) $owner->getKey(), function () use ($owner, $displayName, $forms): AppUser {
            $project = $this->projects->ensure($owner);
            $appUser = $this->finish($project, $this->enumeratorRow($project, $displayName))
                ?? throw new LogicException('An unfinished app user cannot be gone from ODK Central.');

            $this->giveForms($appUser, new Collection($forms));

            return $appUser;
        });
    }

    /**
     * Ends an app user's access. ODK Central first: in the other order the platform could show "revoked"
     * while the token still works. A failure after ODK Central leaves a live row whose token is already
     * refused there, and the same call again finishes it. An app user that is already revoked is returned
     * as it is, with nothing sent.
     *
     * No owner is refused here: an inactive owner's access must still be removable.
     *
     * @throws MissingPrecondition ODK Central is not configured
     * @throws ProvisioningRefused `provisioning_busy`
     * @throws CentralRequestFailed
     */
    public function revoke(AppUser $appUser): AppUser
    {
        if ($appUser->revoked_at !== null) {
            return $appUser;
        }

        $project = Project::query()->findOrFail($appUser->project_id);

        return $this->lock->hold((int) $project->owner_key, function () use ($appUser, $project): AppUser {
            $appUser = AppUser::query()->findOrFail($appUser->getKey());

            if ($appUser->revoked_at !== null) {
                return $appUser;
            }

            if ($project->central_project_id !== null) {
                $this->revokeOnCentral($project, $appUser);
            }

            $this->recordRevocation($appUser);

            return $appUser->refresh();
        });
    }

    /**
     * Makes the row a finished one: confirms what is recorded, or adopts or creates the app user.
     *
     * @return ?AppUser Null when ODK Central no longer has the recorded app user. The row is then revoked.
     */
    private function finish(Project $project, AppUser $appUser): ?AppUser
    {
        $listed = $this->appUsers()->list((int) $project->central_project_id);

        if ($appUser->central_id === null) {
            return $this->store(
                $project,
                $appUser,
                $this->unclaimed($project, $appUser, $listed) ?? $this->create($project, $appUser),
            );
        }

        foreach ($listed as $remote) {
            if ($remote->id === (int) $appUser->central_id && $remote->token !== null) {
                return $this->withToken($appUser, $remote);
            }
        }

        $this->recordRevocation($appUser);

        return null;
    }

    /** The live shared row of the project. The unique `shared_key` makes two inserts converge on one row. */
    private function sharedRow(Project $project): AppUser
    {
        $live = fn (): ?AppUser => AppUser::query()
            ->where('project_id', $project->getKey())
            ->where('scope', AppUserScope::Owner)
            ->whereNull('revoked_at')
            ->first();

        $row = $live();

        if ($row !== null) {
            return $row;
        }

        $now = now();
        $name = config('odk-link.odk.shared_app_user_name');

        $this->database()->table('odk_app_users')->insertOrIgnore([
            'project_id' => $project->getKey(),
            'display_name' => is_string($name) && trim($name) !== '' ? mb_substr(trim($name), 0, 255) : 'Shared access',
            'scope' => AppUserScope::Owner->value,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $live() ?? throw new LogicException('The shared app user row could not be read back.');
    }

    /** @throws AppUserRefused when a live app user of the project, finished or the shared one, has the name */
    private function enumeratorRow(Project $project, string $displayName): AppUser
    {
        $named = AppUser::query()
            ->where('project_id', $project->getKey())
            ->where('display_name', $displayName)
            ->whereNull('revoked_at')
            ->orderBy('id')
            ->first();

        if ($named === null) {
            return AppUser::query()->create([
                'project_id' => $project->getKey(),
                'display_name' => $displayName,
                'scope' => AppUserScope::Enumerator,
            ]);
        }

        if ($named->central_id !== null || $named->scope !== AppUserScope::Enumerator) {
            throw AppUserRefused::because(AppUserRefused::DisplayNameTaken);
        }

        return $named;
    }

    /**
     * The app user ODK Central already has for an unfinished row: one with the row's display name, a token,
     * and an id no row of the project holds. The highest id when there are several.
     *
     * @param  list<RemoteAppUser>  $listed
     */
    private function unclaimed(Project $project, AppUser $appUser, array $listed): ?RemoteAppUser
    {
        $candidates = $this->unclaimedNamed($project, $appUser, $listed, withToken: true);

        if (count($candidates) > 1) {
            Log::warning('ODK Central has more than one unrecorded app user with one display name. The highest id is used.', [
                'central_project_id' => $project->central_project_id,
                'used' => $candidates[0]->id,
                'unused' => array_map(fn (RemoteAppUser $remote): int => $remote->id, array_slice($candidates, 1)),
            ]);
        }

        return $candidates[0] ?? null;
    }

    /**
     * @param  list<RemoteAppUser>  $listed
     * @return list<RemoteAppUser> Highest id first.
     */
    private function unclaimedNamed(Project $project, AppUser $appUser, array $listed, bool $withToken): array
    {
        $held = $this->database()->table('odk_app_users')
            ->where('project_id', $project->getKey())
            ->whereNotNull('central_id')
            ->pluck('central_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $candidates = array_values(array_filter(
            $listed,
            fn (RemoteAppUser $remote): bool => $remote->displayName === $appUser->display_name
                && (! $withToken || $remote->token !== null)
                && ! in_array($remote->id, $held, true),
        ));

        usort($candidates, fn (RemoteAppUser $a, RemoteAppUser $b): int => $b->id <=> $a->id);

        return $candidates;
    }

    /**
     * One `POST`. When its answer is lost the app user is looked for once by its name, in the same call; a
     * second `POST` is never sent.
     */
    private function create(Project $project, AppUser $appUser): RemoteAppUser
    {
        $centralProjectId = (int) $project->central_project_id;

        try {
            return $this->appUsers()->create($centralProjectId, $appUser->display_name);
        } catch (CentralRequestFailed $failed) {
            if (! $failed->outcomeUnknown) {
                throw $failed;
            }

            try {
                return $this->unclaimed($project, $appUser, $this->appUsers()->list($centralProjectId)) ?? throw $failed;
            } catch (CentralRequestFailed) {
                // The read failed too: what the caller needs to know is that the create may have happened.
                throw $failed;
            }
        }
    }

    /**
     * Records the app user on the row, unless another caller already did. The update names the state it
     * expects, so of two callers that both created an app user one wins and the other's is logged.
     */
    private function store(Project $project, AppUser $appUser, RemoteAppUser $remote): AppUser
    {
        if ($remote->token === null) {
            throw CentralRequestFailed::missingKey('app user', 'token');
        }

        $stored = $this->database()->table('odk_app_users')
            ->where('id', $appUser->getKey())
            ->whereNull('central_id')
            ->whereNull('revoked_at')
            ->update([
                'central_id' => $remote->id,
                'token' => $this->encrypted($remote->token),
                'updated_at' => now(),
            ]);

        $current = AppUser::query()->findOrFail($appUser->getKey());

        if ($stored === 0 && (int) $current->central_id !== $remote->id) {
            Log::warning('An ODK Central app user was created for a row that already had one. It is left unused.', [
                'central_project_id' => $project->central_project_id,
                'used' => $current->central_id,
                'unused' => $remote->id,
            ]);
        }

        return $current;
    }

    /** A recorded app user whose token was never stored takes the one ODK Central lists. */
    private function withToken(AppUser $appUser, RemoteAppUser $remote): AppUser
    {
        if ($appUser->getRawOriginal('token') !== null || $remote->token === null) {
            return $appUser;
        }

        $this->database()->table('odk_app_users')
            ->where('id', $appUser->getKey())
            ->whereNull('token')
            ->whereNull('revoked_at')
            ->update(['token' => $this->encrypted($remote->token), 'updated_at' => now()]);

        return AppUser::query()->findOrFail($appUser->getKey());
    }

    /** The value the model's `encrypted` cast stores for a token. */
    private function encrypted(#[SensitiveParameter] string $token): string
    {
        return (new AppUser)->forceFill(['token' => $token])->getAttributes()['token'];
    }

    /**
     * Rows for the forms the app user does not have yet, then the assignment on ODK Central for each of its
     * published forms that is not recorded as assigned.
     *
     * @param  Collection<int, Form>  $forms
     */
    private function giveForms(AppUser $appUser, Collection $forms): void
    {
        if ($forms->isEmpty()) {
            return;
        }

        $now = now();

        $this->database()->table('odk_app_user_forms')->insertOrIgnore(
            $forms->map(fn (Form $form): array => [
                'app_user_id' => $appUser->getKey(),
                'form_id' => $form->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ])->all(),
        );

        $waiting = $this->database()->table('odk_app_user_forms')
            ->where('app_user_id', $appUser->getKey())
            ->whereNull('central_assigned_at')
            ->pluck('form_id')
            ->all();

        $forms
            ->filter(fn (Form $form): bool => $form->published_build_id !== null && in_array($form->getKey(), $waiting))
            ->each(fn (Form $form) => $this->access->sync($form));
    }

    private function revokeOnCentral(Project $project, AppUser $appUser): void
    {
        $centralProjectId = (int) $project->central_project_id;

        if ($appUser->central_id !== null) {
            $this->appUsers()->revoke($centralProjectId, (int) $appUser->central_id);

            return;
        }

        // An unfinished row may have an app user on ODK Central that was never recorded: one the next
        // provisioning would adopt by its name. It is revoked too, token or not.
        foreach ($this->unclaimedNamed($project, $appUser, $this->appUsers()->list($centralProjectId), withToken: false) as $remote) {
            $this->appUsers()->revoke($centralProjectId, $remote->id);
        }
    }

    /** One short transaction, after ODK Central: the stamp, the token cleared, the form rows removed. */
    private function recordRevocation(AppUser $appUser): void
    {
        $this->database()->transaction(function () use ($appUser): void {
            $now = now();

            $this->database()->table('odk_app_users')
                ->where('id', $appUser->getKey())
                ->whereNull('revoked_at')
                ->update(['revoked_at' => $now, 'token' => null, 'updated_at' => $now]);

            $this->database()->table('odk_app_user_forms')->where('app_user_id', $appUser->getKey())->delete();
        });
    }

    private function activeOwner(Model $owner): Model & FormOwner
    {
        CentralConnection::required();

        $owner = $this->models->validateOwner($owner) ?? throw new LogicException('An app user needs an owner.');

        if (! $owner->isActiveOwner()) {
            throw OwnerInactive::for($owner->ownerName());
        }

        return $owner;
    }

    private function database(): ConnectionInterface
    {
        return (new AppUser)->getConnection();
    }

    /** Resolved when a request is about to be made: building the client needs a configured connection. */
    private function appUsers(): AppUsersEndpoint
    {
        return app(AppUsersEndpoint::class);
    }
}
