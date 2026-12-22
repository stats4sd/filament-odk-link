<?php

namespace Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;

/**
 * Stands in for ODK Central over `Http::fake`, for the few routes an owner's project and its app users need:
 * signing in, projects and app users. This suite runs with `ODK_URL` unset, so `install()` also configures
 * the package for the faked server. Every value is synthetic, and a route it does not know fails the test.
 *
 * It is this app's own, small stand-in. What the package does with every answer ODK Central can give is
 * proved in the core package against its fuller fake.
 */
class FakedCentral
{
    public const string Url = 'https://central.test';

    /** @var array<int, array{id: int, name: string, description: ?string, archived: bool}> */
    private array $projects = [];

    /** @var array<int, array{id: int, projectId: int, displayName: string, token: string}> */
    private array $appUsers = [];

    /** @var list<string> */
    private array $requests = [];

    private int $lastId = 0;

    public static function install(): self
    {
        config()->set('odk-link.odk.url', self::Url);
        config()->set('odk-link.odk.username', 'platform@central.test');
        config()->set('odk-link.odk.password', 'synthetic-password');
        config()->set('odk-link.odk.platform_project_id', null);

        $central = new self;

        Http::preventStrayRequests();
        Http::fake([self::Url.'/*' => fn (Request $request) => $central->respond($request)]);

        return $central;
    }

    /**
     * Every request received, as `METHOD /path`, in order.
     *
     * @return list<string>
     */
    public function requests(?string $method = null): array
    {
        return array_values(array_filter(
            $this->requests,
            fn (string $line) => $method === null || str_starts_with($line, strtoupper($method).' '),
        ));
    }

    /** @return list<array{id: int, projectId: int, displayName: string, token: string}> */
    public function appUsers(): array
    {
        return array_values($this->appUsers);
    }

    /** @return list<array{id: int, name: string, description: ?string, archived: bool}> */
    public function projects(): array
    {
        return array_values($this->projects);
    }

    private function respond(Request $request): PromiseInterface
    {
        $method = strtoupper($request->method());
        $path = substr((string) parse_url($request->url(), PHP_URL_PATH), strlen('/v1'));

        $this->requests[] = "{$method} {$path}";

        return match (true) {
            $method === 'POST' && $path === '/sessions' => Http::response(['token' => 'synthetic-session', 'expiresAt' => now()->addDay()->toIso8601ZuluString('millisecond')]),
            $method === 'GET' && $path === '/projects' => Http::response($this->projects()),
            $method === 'POST' && $path === '/projects' => $this->createProject($request),
            $method === 'GET' && preg_match('#^/projects/(\d+)$#', $path, $found) === 1 => isset($this->projects[(int) $found[1]])
                ? Http::response($this->projects[(int) $found[1]])
                : $this->notFound(),
            $method === 'GET' && preg_match('#^/projects/(\d+)/app-users$#', $path, $found) === 1 => Http::response(array_values(array_filter(
                $this->appUsers,
                fn (array $appUser) => $appUser['projectId'] === (int) $found[1],
            ))),
            $method === 'POST' && preg_match('#^/projects/(\d+)/app-users$#', $path, $found) === 1 => $this->createAppUser((int) $found[1], $request),
            $method === 'DELETE' && preg_match('#^/projects/(\d+)/app-users/(\d+)$#', $path, $found) === 1 => $this->deleteAppUser((int) $found[2]),
            default => throw new LogicException("FakedCentral does not fake {$method} {$path}"),
        };
    }

    private function createProject(Request $request): PromiseInterface
    {
        $id = ++$this->lastId;

        $this->projects[$id] = [
            'id' => $id,
            'name' => (string) $request['name'],
            'description' => $request['description'] ?? null,
            'archived' => false,
        ];

        return Http::response($this->projects[$id]);
    }

    private function createAppUser(int $projectId, Request $request): PromiseInterface
    {
        $id = ++$this->lastId;

        $this->appUsers[$id] = [
            'id' => $id,
            'projectId' => $projectId,
            'displayName' => (string) $request['displayName'],
            'token' => hash('sha256', "synthetic-app-user-{$id}"),
        ];

        return Http::response($this->appUsers[$id]);
    }

    private function deleteAppUser(int $id): PromiseInterface
    {
        if (! isset($this->appUsers[$id])) {
            return $this->notFound();
        }

        unset($this->appUsers[$id]);

        return Http::response(['success' => true]);
    }

    private function notFound(): PromiseInterface
    {
        return Http::response(['message' => 'Could not find the resource you were looking for.', 'code' => 404.1], 404);
    }
}
