<?php

namespace Stats4sd\OdkLink\Core\Services\OdkLinkServices;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

trait OdkProjectService
{
    /**
     * Creates a new project in ODK Central
     *
     * @return array $projectInfo
     *
     * @throws RequestException|ConnectionException
     */
    public function createProject(string $name): array
    {
        $token = $this->authenticate();

        // prepend platform identifier to project name;
        $name = (config('app.short_name') ?? config('app.name')) . '- ' . $name;

        // leave 7 characters for the "all " prefix and number suffix for the app user;
        if (Str::length($name) > 57) {
            $name = Str::squish($name);
        }

        if (Str::length($name) > 57) {
            $name = Str::limit($name, limit: 57, end: '');
        }

        return Http::withToken($token)
            ->post("{$this->endpoint}/projects", [
                'name' => $name,
            ])
            ->throw()
            ->json();
    }

    /**
     * Updates a project name
     *
     * @return array $projectInfo
     *
     * @throws RequestException|ConnectionException
     */
    public function updateProject(int $projectId, string $newName): array
    {
        $token = $this->authenticate();

        return Http::withToken($token)
            ->post("{$this->endpoint}/projects/{$projectId}", [
                'name' => $newName,
            ])
            ->throw()
            ->json();
    }

    /**
     * Archives a project. Central requires the name in the same request.
     *
     * @return array $success
     *
     * @throws RequestException|ConnectionException
     */
    public function archiveProject(int $projectId, string $name): array
    {
        $token = $this->authenticate();

        return Http::withToken($token)
            ->post("{$this->endpoint}/projects/{$projectId}", [
                'name' => $name,
                'archived' => true,
            ])
            ->throw()
            ->json();
    }
}
