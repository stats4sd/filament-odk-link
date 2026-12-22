<?php

namespace Stats4sd\OdkLink\Core\Tests\Support;

use Carbon\CarbonImmutable;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use LogicException;
use Stats4sd\OdkLink\Core\Tests\Support\Central\AnswersEntityLists;
use Stats4sd\OdkLink\Core\Tests\Support\Central\AnswersForms;
use Stats4sd\OdkLink\Core\Tests\Support\Central\AnswersProjects;
use Stats4sd\OdkLink\Core\Tests\Support\Central\AnswersSubmissions;

/**
 * A stateful, in-memory ODK Central answering the REST and OData URLs through `Http::fake`.
 *
 * It holds no Eloquent model and reads no table: state is seeded through its own methods or
 * through the same HTTP calls a client makes. All data served is synthetic.
 *
 * Where each shape comes from:
 *
 * RECORDED on ODK Central v2026.3.1, 2026-12-01
 * (docs/code-reviews/2026-12-01-package-review-round-2.md, "What ODK Central v2026.3.1 really does"):
 * - 401.2 for a deleted session, no token and a bad token alike; a revoked app user is 403 at once.
 * - Roles are addressed by system name (`app-user`); role ids differ per install.
 * - Submission list: no paging, no attachment counts, no form version; `updatedAt` null until an
 *   edit or review; deleted rows only with `?deleted=true`.
 * - OData feed: newest first; `$top`, `$skip`, `@odata.nextLink`, `$count`, `$select`, `$filter` on
 *   `__system` fields; the `__system` block; repeats nested only with `$expand=*`, each instance
 *   with its own `__id`, and no key for a repeat with no instances; GeoJSON locations and `$wkt`.
 * - An edit keeps `__id`, changes `meta.instanceID`, raises `edits`, sets `reviewState: edited`.
 * - A delete is soft: gone from list, feed and count, visible with `__system/deletedAt ne null`.
 * - A review `PATCH` sets `updatedAt`; rejected rows stay in the feed.
 * - A late attachment raises `attachmentsPresent` only; a missing attachment is the same 404 as an
 *   unknown name.
 * - `formVersion` is the version at first creation; older versions are still accepted after a publish.
 * - A draft may carry the published version string; publishing it is 409.6 unless `?version=` differs.
 * - An entity list is linked to a draft attachment automatically only when it exists at the form's
 *   first draft; later drafts inherit the state and need `PATCH …/draft/attachments/<name>`.
 * - `webformsEnabled: true` on new forms.
 *
 * DOCUMENTED in the ODK Central API reference, NOT RECORDED (key sets written from the reference,
 * so prove them against a disposable Central before relying on a key the review did not measure):
 * - Session, project, app user, assignment, form, draft, form attachment, field, version, dataset
 *   and entity bodies; `{"success": true}` acknowledgements; the 409.3 and 409.15 conflicts.
 * - The `$skiptoken` inside `@odata.nextLink`. It is opaque: follow the link, never build one.
 * - Error `message` texts. Assert on `code`, which is the contract; the wording here is approximate.
 * - `hash`, `sha`, `sha256`, `enketoId` and `draftToken` are synthetic digests of the uploaded bytes.
 *
 * NOT FAKED (the request throws a LogicException rather than guess): see `respond()`.
 */
class FakeOdkCentral
{
    use AnswersEntityLists;
    use AnswersForms;
    use AnswersProjects;
    use AnswersSubmissions;

    /** @var array<int, string> */
    private array $liveTokens = [];

    private int $sessionsOpened = 0;

    private int $lastActorId = 100;

    private CarbonImmutable $clock;

    /** @var ?array{email: string, password: string} */
    private ?array $credentials = null;

    /** @var array<int, array{method: string, route: string, times: int, status: ?int, code: ?float, message: ?string}> */
    private array $failures = [];

    /** @var array<int, string> */
    private array $requests = [];

    /** Passing a project and form seeds one published form and makes it the target of `submit()` and friends. */
    public function __construct(?int $projectId = null, ?string $formId = null, ?string $formVersion = null)
    {
        $this->clock = CarbonImmutable::parse('2026-06-01T10:00:00.000Z');

        if ($projectId === null) {
            return;
        }

        $this->hasProject($projectId, "Synthetic Project {$projectId}");

        if ($formId === null) {
            return;
        }

        $this->hasPublishedForm($projectId, $formId, $formVersion ?? '1');
        $this->useForm($projectId, $formId);
    }

    /** Route every outgoing request of the HTTP client to this fake. */
    public function fake(): static
    {
        Http::fake(fn (Request $request) => $this->respond($request));

        return $this;
    }

    /** Only these credentials open a session; without this call any credentials do. */
    public function acceptOnly(string $email, string $password): static
    {
        $this->credentials = ['email' => $email, 'password' => $password];

        return $this;
    }

    public function invalidateSessions(): void
    {
        $this->liveTokens = [];
    }

    public function sessionsOpened(): int
    {
        return $this->sessionsOpened;
    }

    /**
     * Answer the next matching request(s) with a failure instead of handling them. State is untouched.
     *
     * With a `$code` the body is Central's JSON problem (`message`, `code`). Without one it is the
     * HTML page a proxy in front of Central returns for a 502 or 503, which is not JSON.
     *
     * @param  string  $route  the path after `/v1`, with `*` wildcards, for example `/projects/99/forms/*`
     */
    public function failNext(string $method, string $route, int $status = 503, ?float $code = null, ?string $message = null, int $times = 1): static
    {
        $this->failures[] = ['method' => strtoupper($method), 'route' => $route, 'times' => $times, 'status' => $status, 'code' => $code, 'message' => $message];

        return $this;
    }

    /** Make the next matching request(s) fail to connect, as a timeout does. State is untouched. */
    public function timeOutNext(string $method, string $route, int $times = 1): static
    {
        $this->failures[] = ['method' => strtoupper($method), 'route' => $route, 'times' => $times, 'status' => null, 'code' => null, 'message' => null];

        return $this;
    }

    /**
     * Every request received, as `METHOD /route`, in order. Includes the ones answered with an injected failure.
     *
     * @return array<int, string>
     */
    public function requests(?string $method = null, string $route = '*'): array
    {
        return array_values(array_filter(
            $this->requests,
            fn (string $line) => Str::is(($method === null ? '*' : strtoupper($method)) . " {$route}", $line),
        ));
    }

    /**
     * Not faked, and answered with a LogicException so a test cannot mistake it for Central:
     * OpenRosa (`formList`, XML submission upload) and submission creation or edit over REST
     * (use `submit()` and `edit()`), draft submissions, submission versions, audits and comments,
     * `/roles`, web users, form and submission CSV or zip exports, entity restore, purge and
     * `$filter` on the entity feed, XLSForm conversion errors and warnings (400.15, 400.16:
     * inject them with `failNext()`), encryption, public links, backups and analytics.
     */
    public function respond(Request $request): PromiseInterface
    {
        $path = rawurldecode((string) parse_url($request->url(), PHP_URL_PATH));
        $route = Str::after($path, '/v1');
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $method = strtoupper($request->method());

        $this->requests[] = "{$method} {$route}";

        $failure = $this->takeFailure($method, $route);

        if ($failure !== null) {
            return $failure($request);
        }

        if ($route === '/sessions' && $method === 'POST') {
            return $this->openSession($request);
        }

        if (preg_match('#^/key/([^/]+)(/.*)$#', $route, $found) === 1) {
            return $this->respondToAppUser($found[1], $method, $found[2]);
        }

        if (! $this->isAuthenticated($request)) {
            return $this->problem(401.2, 'Could not authenticate with the provided credentials.');
        }

        if ($method === 'DELETE' && preg_match('#^/sessions/([^/]+)$#', $route, $found) === 1) {
            $this->liveTokens = array_values(array_diff($this->liveTokens, [$found[1]]));

            return $this->success();
        }

        $routes = [
            ...$this->submissionRoutes(),
            ...$this->entityListRoutes(),
            ...$this->formRoutes(),
            ...$this->projectRoutes(),
        ];

        foreach ($routes as [$routeMethod, $pattern, $handler]) {
            if ($routeMethod === $method && preg_match($pattern, $route, $found) === 1) {
                return $handler($request, $query, ...array_slice($found, 1));
            }
        }

        throw new LogicException("FakeOdkCentral does not fake {$method} {$request->url()}");
    }

    private function openSession(Request $request): PromiseInterface
    {
        $given = ['email' => $request['email'] ?? null, 'password' => $request['password'] ?? null];

        if ($this->credentials !== null && $given !== $this->credentials) {
            return $this->problem(401.2, 'Could not authenticate with the provided credentials.');
        }

        $this->sessionsOpened++;
        $token = "synthetic-session-{$this->sessionsOpened}";
        $this->liveTokens[] = $token;

        return Http::response([
            'token' => $token,
            'csrf' => "synthetic-csrf-{$this->sessionsOpened}",
            'expiresAt' => $this->clock->addDay()->format('Y-m-d\TH:i:s.v\Z'),
            'createdAt' => $this->timestamp(),
        ], 200);
    }

    private function isAuthenticated(Request $request): bool
    {
        $token = str_replace('Bearer ', '', $request->header('Authorization')[0] ?? '');

        return in_array($token, $this->liveTokens, true);
    }

    /** @return ?callable(Request): PromiseInterface */
    private function takeFailure(string $method, string $route): ?callable
    {
        foreach ($this->failures as $index => $failure) {
            if ($failure['method'] !== $method || ! Str::is($failure['route'], $route)) {
                continue;
            }

            $this->failures[$index]['times']--;

            if ($this->failures[$index]['times'] <= 0) {
                unset($this->failures[$index]);
            }

            return match (true) {
                $failure['status'] === null => Http::failedConnection('cURL error 28: Operation timed out (synthetic)'),
                $failure['code'] !== null => fn () => Http::response(['message' => $failure['message'] ?? 'Synthetic failure.', 'code' => $failure['code']], $failure['status']),
                default => fn () => Http::response(
                    "<html><head><title>{$failure['status']} Synthetic Gateway Failure</title></head><body></body></html>",
                    $failure['status'],
                    ['Content-Type' => 'text/html'],
                ),
            };
        }

        return null;
    }

    /** @param  array<mixed>|string  $body */
    private function json(array | string $body, int $status = 200): PromiseInterface
    {
        return Http::response($body, $status);
    }

    private function success(): PromiseInterface
    {
        return Http::response(['success' => true], 200);
    }

    /** @param  ?array<string, mixed>  $details */
    private function problem(float $code, string $message, ?array $details = null): PromiseInterface
    {
        return Http::response([
            'message' => $message,
            'code' => $code,
            ...($details === null ? [] : ['details' => $details]),
        ], (int) floor($code));
    }

    private function notFound(): PromiseInterface
    {
        return $this->problem(404.1, 'Could not find the resource you were looking for.');
    }

    private function forbidden(): PromiseInterface
    {
        return $this->problem(403.1, 'The authentication you provided does not have rights to perform that action.');
    }

    /** @param  array<string, string>  $fieldsAndValues */
    private function alreadyExists(array $fieldsAndValues): PromiseInterface
    {
        $fields = implode(',', array_keys($fieldsAndValues));
        $values = implode(',', $fieldsAndValues);

        return $this->problem(409.3, "A resource already exists with {$fields} value(s) of {$values}.", [
            'fields' => array_keys($fieldsAndValues),
            'values' => array_values($fieldsAndValues),
        ]);
    }

    private function nextActorId(): int
    {
        return ++$this->lastActorId;
    }

    private function tick(): string
    {
        $this->clock = $this->clock->addMinute();

        return $this->timestamp();
    }

    private function timestamp(): string
    {
        return $this->clock->format('Y-m-d\TH:i:s.v\Z');
    }
}
