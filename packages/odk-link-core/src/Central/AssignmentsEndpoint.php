<?php

namespace Stats4sd\OdkLink\Core\Central;

use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;

/**
 * The assignments of app users to one form on ODK Central. Every assignment URL is built here.
 *
 * The role is always the system name `app-user`: role ids differ per install. No method takes a role and
 * there is no project-level assignment, so nothing here can make an app user a manager of a project.
 */
class AssignmentsEndpoint
{
    private const string Role = 'app-user';

    public function __construct(private CentralClient $client) {}

    /**
     * The ids of the actors that hold the app-user role on the form.
     *
     * @return list<int>
     *
     * @throws CentralRequestFailed
     */
    public function appUsersOf(int $project, string $xmlFormId): array
    {
        $actors = [];

        foreach ($this->client->get($this->path($project, $xmlFormId)) as $actor) {
            if (! is_array($actor) || ! is_int($actor['id'] ?? null)) {
                throw CentralRequestFailed::missingKey('assignment', 'id');
            }

            $actors[] = $actor['id'];
        }

        return $actors;
    }

    /**
     * An assignment ODK Central already has is made.
     *
     * @throws CentralRequestFailed
     */
    public function assign(int $project, string $xmlFormId, int $actorId): void
    {
        try {
            $this->client->post("{$this->path($project, $xmlFormId)}/{$actorId}");
        } catch (CentralRequestFailed $failed) {
            if (! $failed->isAlreadyExists()) {
                throw $failed;
            }
        }
    }

    /**
     * An assignment ODK Central does not have is removed.
     *
     * @throws CentralRequestFailed
     */
    public function unassign(int $project, string $xmlFormId, int $actorId): void
    {
        try {
            $this->client->delete("{$this->path($project, $xmlFormId)}/{$actorId}");
        } catch (CentralRequestFailed $failed) {
            if (! $failed->isNotFound()) {
                throw $failed;
            }
        }
    }

    private function path(int $project, string $xmlFormId): string
    {
        return "/projects/{$project}/forms/" . rawurlencode($xmlFormId) . '/assignments/' . self::Role;
    }
}
