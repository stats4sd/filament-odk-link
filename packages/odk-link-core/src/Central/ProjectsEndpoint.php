<?php

namespace Stats4sd\OdkLink\Core\Central;

use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;

/** The project routes of ODK Central. Every project URL is built here. */
class ProjectsEndpoint
{
    public function __construct(private CentralClient $client) {}

    /**
     * Every project the platform's account can see, archived ones included.
     *
     * @return list<RemoteProject>
     *
     * @throws CentralRequestFailed
     */
    public function list(): array
    {
        $projects = [];

        foreach ($this->client->get('/projects') as $body) {
            $projects[] = RemoteProject::fromResponse(is_array($body) ? $body : []);
        }

        return $projects;
    }

    /**
     * Null when ODK Central has no such project.
     *
     * @throws CentralRequestFailed
     */
    public function find(int $id): ?RemoteProject
    {
        try {
            return RemoteProject::fromResponse($this->client->get("/projects/{$id}"));
        } catch (CentralRequestFailed $failed) {
            return $failed->isNotFound() ? null : throw $failed;
        }
    }

    /** @throws CentralRequestFailed */
    public function create(string $name, string $description): RemoteProject
    {
        return RemoteProject::fromResponse($this->client->post('/projects', ['name' => $name, 'description' => $description]));
    }
}
