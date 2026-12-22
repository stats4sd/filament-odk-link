<?php

namespace Tests\Central\Support;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use SensitiveParameter;
use Stats4sd\OdkLink\Core\Central\DraftCredential;

/**
 * Talks to a real ODK Central for the opt-in scenario suite, and owns the disposable
 * projects a run creates.
 *
 * Run against ODK Central v2026.3.1 on 2026-12-22 (`POST /v1/sessions`, `POST /v1/projects`, `GET` and
 * `DELETE /v1/projects/{id}`, `DELETE /v1/sessions/{token}`, the reads of a form's versions, draft and draft
 * submissions, the requests of an app user under `/v1/key/{token}` and a submission to a draft under
 * `/v1/test/{token}`).
 *
 * It only ever deletes a project that this instance created, or was told the package created
 * (`track()`), and whose name still carries the disposable prefix. It edits no project, and it reads
 * the list of projects only to name the ones that carry the prefix (`disposableProjects()`).
 *
 * A token is never put in an exception here: the requests that carry one in their address do not
 * use `throw()`, whose message is the address.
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

    /**
     * Points the package at the same server and account, and makes every project the package creates
     * carry the disposable prefix, so the sandbox's own rule lets it be deleted afterwards.
     */
    public function configurePackage(): void
    {
        config()->set('odk-link.odk.url', $this->url);
        config()->set('odk-link.odk.username', $this->username);
        config()->set('odk-link.odk.password', $this->password);
        config()->set('odk-link.odk.platform_project_id', null);
        config()->set('odk-link.odk.project_prefix', self::ProjectPrefix);
    }

    /** The host name of the server, for what must not be written down with it. */
    public function host(): string
    {
        return (string) parse_url($this->url, PHP_URL_HOST);
    }

    /**
     * The version the server reports about itself, from the page its web server gives to anyone: `version.txt`
     * at the root, outside the API. Blank when the server does not have it.
     */
    public function version(): string
    {
        $answer = Http::connectTimeout(5)->timeout(30)->get("{$this->url}/version.txt");

        return $answer->successful() ? trim(Str::limit($answer->body(), 500, '')) : '';
    }

    /** @return list<string> The values that must never reach a file or a message. */
    public function secrets(): array
    {
        return array_values(array_filter([$this->password, $this->username, $this->token]));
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

    /** Takes over a project the package created, so it is deleted with the others. The prefix rule still holds. */
    public function track(int $projectId): void
    {
        if (! in_array($projectId, $this->createdProjectIds, true)) {
            $this->createdProjectIds[] = $projectId;
        }
    }

    /**
     * Every project of the server whose name carries the disposable prefix, for the check that a run left
     * nothing behind. Read only: delete one with `track()` and `deleteCreatedProjects()`.
     *
     * @return list<array{id: int, name: string}>
     */
    public function disposableProjects(): array
    {
        $projects = [];

        foreach ($this->authenticatedRequest()->get('projects')->throw()->json() as $project) {
            if (str_starts_with((string) $project['name'], self::ProjectPrefix)) {
                $projects[] = ['id' => (int) $project['id'], 'name' => (string) $project['name']];
            }
        }

        return $projects;
    }

    /**
     * Ends a session that is not the sandbox's own, as an administrator does: the platform's session
     * (runbook step 20), or an app user's, which is what "Revoke access" does in ODK Central.
     */
    public function dropSession(#[SensitiveParameter] string $token): void
    {
        $status = $this->authenticatedRequest()->delete('sessions/'.rawurlencode($token))->status();

        if ($status !== 200) {
            throw new RuntimeException("ODK Central did not end the session: it answered {$status}.");
        }
    }

    /**
     * The versions ODK Central has published for the form, oldest first. Empty for a form that has only a draft.
     *
     * @return list<string>
     */
    public function versionsOf(int $projectId, string $xmlFormId): array
    {
        $versions = $this->authenticatedRequest()->get($this->formPath($projectId, $xmlFormId).'/versions')->throw()->json();

        usort($versions, fn (array $a, array $b): int => strcmp((string) $a['publishedAt'], (string) $b['publishedAt']));

        return array_map(fn (array $version): string => (string) $version['version'], $versions);
    }

    /**
     * The form's draft as ODK Central holds it, or null when it has none: its version, a digest of its draft
     * token (never the token, so two drafts can be told apart in an expectation) and each file it expects
     * with ODK Central's MD5 of it, null while it has none.
     *
     * @return ?array{version: string, tokenDigest: string, attachments: array<string, ?string>}
     */
    public function draftOf(int $projectId, string $xmlFormId): ?array
    {
        $draft = $this->authenticatedRequest()->get($this->formPath($projectId, $xmlFormId).'/draft');

        if ($draft->notFound()) {
            return null;
        }

        $attachments = [];

        foreach ($this->authenticatedRequest()->get($this->formPath($projectId, $xmlFormId).'/draft/attachments')->throw()->json() as $attachment) {
            $attachments[(string) $attachment['name']] = $attachment['blobExists'] ? (string) $attachment['hash'] : null;
        }

        ksort($attachments);

        return [
            'version' => (string) $draft->throw()->json('version'),
            'tokenDigest' => hash('sha256', (string) $draft->json('draftToken')),
            'attachments' => $attachments,
        ];
    }

    /** How many test submissions ODK Central holds for the form's draft. */
    public function draftSubmissionCount(int $projectId, string $xmlFormId): int
    {
        return count($this->authenticatedRequest()->get($this->formPath($projectId, $xmlFormId).'/draft/submissions')->throw()->json());
    }

    /**
     * One test submission to a form's draft, sent to the address the package gives a device for it
     * (`DraftCredential::serverUrl()`), the way ODK Collect does. The address carries the draft token: never
     * call `throw()` on the answer.
     */
    public function submitToDraft(DraftCredential $credential, string $xmlFormId, string $version): Response
    {
        return Http::withHeaders(['X-OpenRosa-Version' => '1.0'])
            ->connectTimeout(5)
            ->timeout(30)
            ->attach('xml_submission_file', self::submissionXml($xmlFormId, $version), 'submission.xml', ['Content-Type' => 'text/xml'])
            ->post($credential->serverUrl().'/submission');
    }

    /**
     * The actors that hold a role on the project itself, with the role's id.
     *
     * @return list<array{actorId: int, roleId: int}>
     */
    public function projectAssignments(int $projectId): array
    {
        return $this->authenticatedRequest()->get("projects/{$projectId}/assignments")->throw()->json();
    }

    /**
     * The actors that hold a role on one form, with the role's id.
     *
     * @return list<array{actorId: int, roleId: int}>
     */
    public function formAssignments(int $projectId, string $xmlFormId): array
    {
        return $this->authenticatedRequest()->get("projects/{$projectId}/forms/".rawurlencode($xmlFormId).'/assignments')->throw()->json();
    }

    /**
     * The app users ODK Central lists for the project, without their tokens.
     *
     * @return list<array{id: int, displayName: string, hasToken: bool}>
     */
    public function appUsers(int $projectId): array
    {
        return array_map(
            fn (array $appUser): array => ['id' => (int) $appUser['id'], 'displayName' => (string) $appUser['displayName'], 'hasToken' => filled($appUser['token'] ?? null)],
            $this->authenticatedRequest()->get("projects/{$projectId}/app-users")->throw()->json(),
        );
    }

    /** How many submissions ODK Central holds for the form. */
    public function submissionCount(int $projectId, string $xmlFormId): int
    {
        return count($this->authenticatedRequest()->get("projects/{$projectId}/forms/".rawurlencode($xmlFormId).'/submissions')->throw()->json());
    }

    /**
     * A request as the app user that holds the token: everything under `/v1/key/{token}`, the way ODK
     * Collect reaches the server. Never call `throw()` on its answer: the message would carry the token.
     */
    public function asAppUser(#[SensitiveParameter] string $token): PendingRequest
    {
        return Http::baseUrl("{$this->url}/v1/key/".rawurlencode($token))
            ->withHeaders(['X-OpenRosa-Version' => '1.0'])
            ->connectTimeout(5)
            ->timeout(30);
    }

    /** One submission to a form, as ODK Collect sends it. */
    public function submitAsAppUser(#[SensitiveParameter] string $token, int $projectId, string $xmlFormId, string $version): Response
    {
        return $this->asAppUser($token)
            ->attach('xml_submission_file', self::submissionXml($xmlFormId, $version), 'submission.xml', ['Content-Type' => 'text/xml'])
            ->post("projects/{$projectId}/submission");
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

        $this->authenticatedRequest()->delete('sessions/'.rawurlencode($this->token));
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

    private function formPath(int $projectId, string $xmlFormId): string
    {
        return "projects/{$projectId}/forms/".rawurlencode($xmlFormId);
    }

    /** A synthetic submission with nothing but its instance id: ODK Central reads the form id, the version and that. */
    private static function submissionXml(string $xmlFormId, string $version): string
    {
        $instanceId = 'uuid:'.Str::uuid();

        return "<data id=\"{$xmlFormId}\" version=\"{$version}\"><meta><instanceID>{$instanceId}</instanceID></meta></data>";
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
