<?php

namespace Stats4sd\OdkLink\Core\Central;

use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;

/** The app-user routes of ODK Central. Every app-user URL is built here. */
class AppUsersEndpoint
{
    public function __construct(private CentralClient $client) {}

    /**
     * The app users of the project that were not deleted there, each with its token.
     *
     * @return list<RemoteAppUser>
     *
     * @throws CentralRequestFailed
     */
    public function list(int $project): array
    {
        $appUsers = [];

        foreach ($this->client->get($this->path($project)) as $body) {
            $appUsers[] = RemoteAppUser::fromResponse(is_array($body) ? $body : []);
        }

        return $appUsers;
    }

    /**
     * A new app user. It has no role anywhere until a form is assigned to it.
     *
     * @throws CentralRequestFailed
     */
    public function create(int $project, string $displayName): RemoteAppUser
    {
        return RemoteAppUser::fromResponse($this->client->post($this->path($project), ['displayName' => $displayName]));
    }

    /**
     * Deletes the app user, which ends its token at once. An app user ODK Central no longer has is revoked.
     *
     * @throws CentralRequestFailed
     */
    public function revoke(int $project, int $actorId): void
    {
        try {
            $this->client->delete("{$this->path($project)}/{$actorId}");
        } catch (CentralRequestFailed $failed) {
            if (! $failed->isNotFound()) {
                throw $failed;
            }
        }
    }

    private function path(int $project): string
    {
        return "/projects/{$project}/app-users";
    }
}
