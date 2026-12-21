<?php

namespace Tests\Central\Support;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Talks to a real ODK Central for the opt-in scenario suite, and owns the disposable
 * projects a run creates.
 *
 * Written against the documented Central REST API (`POST /v1/sessions`, `POST /v1/projects`,
 * `GET` and `DELETE /v1/projects/{id}`, `DELETE /v1/sessions/{token}`). It has NOT been run
 * against a live Central yet: treat the first run as the verification of this class.
 *
 * It only ever deletes a project that this instance created and whose name still carries
 * the disposable prefix. It never lists, edits or deletes any other project.
 */
class CentralSandbox
{
    public const string ProjectPrefix = 'odk-link-e2e-';

    private ?string $token = null;

    /** @var array<int, int> */
    private array $createdProjectIds = [];

    public function __construct(
        private string $url,
        private string $username,
        private string $password,
    ) {}

    public static function isConfigured(): bool
    {
        return filled(env('ODK_E2E_URL')) && filled(env('ODK_E2E_USERNAME')) && filled(env('ODK_E2E_PASSWORD'));
    }

    public static function fromEnvironment(): self
    {
        if (! self::isConfigured()) {
            throw new RuntimeException('Set ODK_E2E_URL, ODK_E2E_USERNAME and ODK_E2E_PASSWORD to run the Central scenario suite.');
        }

        return new self(rtrim((string) env('ODK_E2E_URL'), '/'), (string) env('ODK_E2E_USERNAME'), (string) env('ODK_E2E_PASSWORD'));
    }

    public function authenticate(): void
    {
        $this->token = $this->request()
            ->post('sessions', ['email' => $this->username, 'password' => $this->password])
            ->throw()
            ->json('token');
    }

    public function isAuthenticated(): bool
    {
        return $this->token !== null;
    }

    /**
     * @return array{id: int, name: string}
     */
    public function createDisposableProject(): array
    {
        $name = self::ProjectPrefix.now()->format('Ymd-His').'-'.Str::lower(Str::random(6));

        $project = $this->authenticatedRequest()
            ->post('projects', ['name' => $name])
            ->throw()
            ->json();

        $this->createdProjectIds[] = (int) $project['id'];

        return ['id' => (int) $project['id'], 'name' => (string) $project['name']];
    }

    /**
     * @return array<string, mixed>|null Null when Central no longer has the project.
     */
    public function findProject(int $projectId): ?array
    {
        $response = $this->authenticatedRequest()->get("projects/{$projectId}");

        if ($response->notFound()) {
            return null;
        }

        return $response->throw()->json();
    }

    public function deleteCreatedProjects(): void
    {
        foreach ($this->createdProjectIds as $index => $projectId) {
            $project = $this->findProject($projectId);

            if ($project !== null) {
                $this->deleteDisposableProject($projectId, (string) $project['name']);
            }

            unset($this->createdProjectIds[$index]);
        }
    }

    public function endSession(): void
    {
        if ($this->token === null) {
            return;
        }

        $this->authenticatedRequest()->delete("sessions/{$this->token}");
        $this->token = null;
    }

    private function deleteDisposableProject(int $projectId, string $name): void
    {
        if (! str_starts_with($name, self::ProjectPrefix)) {
            throw new RuntimeException("Refusing to delete Central project {$projectId}: its name no longer starts with ".self::ProjectPrefix);
        }

        $this->authenticatedRequest()
            ->delete("projects/{$projectId}")
            ->throw();
    }

    private function authenticatedRequest(): PendingRequest
    {
        if ($this->token === null) {
            throw new RuntimeException('Call authenticate() before using the Central sandbox.');
        }

        return $this->request()->withToken($this->token);
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl("{$this->url}/v1")
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(30);
    }
}
