<?php

namespace Stats4sd\OdkLink\Core\Central;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use LogicException;
use Stats4sd\OdkLink\Core\Contracts\FormOwner;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Exceptions\ProvisioningRefused;
use Stats4sd\OdkLink\Core\Host\HostEnvironment;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;
use Stats4sd\OdkLink\Core\Support\ProvisioningLock;

/**
 * Gives an owner its project on ODK Central, or the platform its own when no owner is named. It is an
 * "ensure": it reads first and writes only what is missing, so calling it again after any failure is the
 * repair.
 *
 * It decides nothing about who is asking: `Actions\EnsureProject`, the workbook checker and the jobs of later
 * milestones authorise. It does refuse an inactive owner itself, so no caller can pass that by.
 *
 * Each local write is one statement and no transaction is open during a request. A project that ODK Central
 * made and this installation did not record carries the marker of `ProjectIdentity` and is adopted by the
 * next call. A project that was recorded and is gone from ODK Central is never made again: it held forms and
 * submissions.
 */
class ProjectProvisioner
{
    public function __construct(
        private ConfiguredModels $models,
        private ProjectIdentity $identity,
        private ProvisioningLock $lock,
    ) {}

    /**
     * @throws MissingPrecondition ODK Central is not configured, or the configured platform project cannot be used
     * @throws OwnerInactive
     * @throws ProvisioningRefused `project_missing_on_central`, `project_archived` or `provisioning_busy`
     * @throws CentralRequestFailed
     */
    public function ensure(?Model $owner): Project
    {
        CentralConnection::required();

        $owner = $this->models->validateOwner($owner);

        if ($owner !== null && ! $owner->isActiveOwner()) {
            throw OwnerInactive::for($owner->ownerName());
        }

        $ownerKey = $owner === null ? 0 : (int) $owner->getKey();
        $project = $this->row($ownerKey);

        if ($project?->archived_at !== null) {
            throw ProvisioningRefused::because(ProvisioningRefused::ProjectArchived);
        }

        if ($project?->central_project_id !== null) {
            return $this->confirm($project);
        }

        return $this->lock->hold($ownerKey, fn (): Project => $this->provision($owner, $ownerKey));
    }

    /** A recorded project must still be there, and open. */
    private function confirm(Project $project): Project
    {
        $remote = $this->projects()->find((int) $project->central_project_id);

        if ($remote === null) {
            throw ProvisioningRefused::because(ProvisioningRefused::ProjectMissingOnCentral);
        }

        if ($remote->archived) {
            throw ProvisioningRefused::because(ProvisioningRefused::ProjectArchived);
        }

        return $project;
    }

    private function provision((Model & FormOwner) | null $owner, int $ownerKey): Project
    {
        $now = now();

        (new Project)->getConnection()->table('odk_projects')->insertOrIgnore([
            'owner_id' => $owner?->getKey(),
            'name' => $this->identity->name($owner),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $project = $this->row($ownerKey) ?? throw new LogicException('The project row could not be read back.');

        if ($project->archived_at !== null) {
            throw ProvisioningRefused::because(ProvisioningRefused::ProjectArchived);
        }

        if ($project->central_project_id !== null) {
            // Another caller finished while this one waited for the lock.
            return $project;
        }

        $remote = $this->configuredPlatformProject($ownerKey)
            ?? $this->marked($ownerKey)
            ?? $this->create($owner, $ownerKey);

        if ($remote->archived) {
            throw ProvisioningRefused::because(ProvisioningRefused::ProjectArchived);
        }

        return $this->adopt($project, $remote, $ownerKey);
    }

    /** The project named by `odk.platform_project_id`, for the platform's own row only. */
    private function configuredPlatformProject(int $ownerKey): ?RemoteProject
    {
        $configured = $this->configuredPlatformProjectId();

        if ($ownerKey !== 0 || $configured === null) {
            return null;
        }

        return $this->projects()->find($configured)
            ?? throw MissingPrecondition::because(HostEnvironment::platformProjectMissing($configured));
    }

    private function configuredPlatformProjectId(): ?int
    {
        $configured = config('odk-link.odk.platform_project_id');

        return is_numeric($configured) && (int) $configured > 0 ? (int) $configured : null;
    }

    /** The project ODK Central already has for this owner: the lowest id that carries the marker. */
    private function marked(int $ownerKey): ?RemoteProject
    {
        $marked = array_values(array_filter(
            $this->projects()->list(),
            fn (RemoteProject $project): bool => $this->identity->isMarked($project, $ownerKey),
        ));

        usort($marked, fn (RemoteProject $a, RemoteProject $b): int => $a->id <=> $b->id);

        if (count($marked) > 1) {
            // Nothing is deleted on ODK Central: an administrator decides what the others are.
            Log::warning('ODK Central has more than one project for an owner. The lowest id is used.', [
                'owner_key' => $ownerKey,
                'used' => $marked[0]->id,
                'unused' => array_map(fn (RemoteProject $project): int => $project->id, array_slice($marked, 1)),
            ]);
        }

        return $marked[0] ?? null;
    }

    /**
     * One `POST`. When its answer is lost the project is looked for once by its marker, in the same call;
     * a second `POST` is never sent.
     */
    private function create((Model & FormOwner) | null $owner, int $ownerKey): RemoteProject
    {
        try {
            return $this->projects()->create($this->identity->name($owner), $this->identity->description($ownerKey));
        } catch (CentralRequestFailed $failed) {
            if (! $failed->outcomeUnknown) {
                throw $failed;
            }

            try {
                return $this->marked($ownerKey) ?? throw $failed;
            } catch (CentralRequestFailed) {
                // The read failed too: what the caller needs to know is that the create may have happened.
                throw $failed;
            }
        }
    }

    /**
     * Records the project on the row, unless another caller already did. The update names the state it
     * expects, so of two callers that both created a project one wins and the other's project is logged.
     */
    private function adopt(Project $project, RemoteProject $remote, int $ownerKey): Project
    {
        try {
            $adopted = $project->getConnection()->table('odk_projects')
                ->where('id', $project->getKey())
                ->whereNull('central_project_id')
                ->update([
                    'central_project_id' => $remote->id,
                    'name' => mb_substr($remote->name, 0, ProjectIdentity::NameLength),
                    'updated_at' => now(),
                ]);
        } catch (UniqueConstraintViolationException $exception) {
            // The project is already another owner's. Only a configured platform project can be: a marker names one owner.
            $configured = $this->configuredPlatformProjectId();

            throw $ownerKey === 0 && $configured !== null
                ? MissingPrecondition::because(HostEnvironment::platformProjectInUse($configured))
                : $exception;
        }

        $current = $this->row($ownerKey) ?? throw new LogicException('The project row could not be read back.');

        if ($adopted === 0 && (int) $current->central_project_id !== $remote->id) {
            Log::warning('An ODK Central project was created for an owner that already had one. It is left unused.', [
                'owner_key' => $ownerKey,
                'used' => $current->central_project_id,
                'unused' => $remote->id,
            ]);
        }

        return $current;
    }

    private function row(int $ownerKey): ?Project
    {
        return Project::query()->where('owner_key', $ownerKey)->first();
    }

    /** Resolved when a request is about to be made: building the client needs a configured connection. */
    private function projects(): ProjectsEndpoint
    {
        return app(ProjectsEndpoint::class);
    }
}
