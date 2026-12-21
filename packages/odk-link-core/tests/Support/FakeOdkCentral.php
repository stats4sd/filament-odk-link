<?php

namespace Stats4sd\OdkLink\Core\Tests\Support;

use Carbon\CarbonImmutable;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;

/**
 * A stateful stand-in for one form on ODK Central, answering the URLs the core requests.
 *
 * Response shapes follow what ODK Central v2026.3.1 returned when probed on 2026-12-01
 * (docs/code-reviews/2026-12-01-package-review-round-2.md, "What ODK Central v2026.3.1 really does"):
 * list and feed are newest first, an edit keeps `__id` and changes `meta.instanceID`, a deleted
 * submission vanishes, and a late attachment raises `attachmentsPresent` without touching `updatedAt`.
 * All data served is synthetic.
 */
class FakeOdkCentral
{
    /** @var array<string, array<string, mixed>> */
    private array $submissions = [];

    /** @var array<int, string> */
    private array $liveTokens = [];

    private int $sessionsOpened = 0;

    private CarbonImmutable $clock;

    private ?Closure $beforeNextFeedResponse = null;

    public function __construct(
        private int $projectId,
        private string $formId,
        private string $formVersion,
    ) {
        $this->clock = CarbonImmutable::parse('2026-06-01T10:00:00.000Z');
    }

    /**
     * @param  array<string, mixed>  $answers  form fields as the feed nests them; repeats are lists of instances
     * @param  array<string, ?string>  $attachments  file name => bytes, or null for a file the device has not uploaded yet
     */
    public function submit(string $instanceId, array $answers, ?string $formVersion = null, array $attachments = []): void
    {
        $this->submissions[$instanceId] = [
            'instanceId' => $instanceId,
            'currentInstanceId' => $instanceId,
            'answers' => $answers,
            'formVersion' => $formVersion ?? $this->formVersion,
            'createdAt' => $this->tick(),
            'versionCreatedAt' => $this->timestamp(),
            'updatedAt' => null,
            'deletedAt' => null,
            'reviewState' => null,
            'edits' => 0,
            'attachments' => $attachments,
        ];
    }

    /** An edit as Enketo or Collect send it: same logical submission, new instance id. */
    public function edit(string $instanceId, array $answers): string
    {
        $submission = $this->submissions[$instanceId];
        $edits = $submission['edits'] + 1;
        $editedAt = $this->tick();

        $this->submissions[$instanceId] = [
            ...$submission,
            'currentInstanceId' => "{$instanceId}-edit-{$edits}",
            'answers' => [...$submission['answers'], ...$answers],
            'versionCreatedAt' => $editedAt,
            'updatedAt' => $editedAt,
            'reviewState' => 'edited',
            'edits' => $edits,
        ];

        return "{$instanceId}-edit-{$edits}";
    }

    public function review(string $instanceId, ?string $reviewState): void
    {
        $this->submissions[$instanceId]['reviewState'] = $reviewState;
        $this->submissions[$instanceId]['updatedAt'] = $this->tick();
    }

    public function delete(string $instanceId): void
    {
        $this->submissions[$instanceId]['deletedAt'] = $this->tick();
    }

    public function uploadAttachment(string $instanceId, string $name, string $bytes): void
    {
        if (! array_key_exists($name, $this->submissions[$instanceId]['attachments'])) {
            throw new LogicException("ODK Central refuses an attachment the submission does not expect: {$name}");
        }

        $this->submissions[$instanceId]['attachments'][$name] = $bytes;
    }

    public function invalidateSessions(): void
    {
        $this->liveTokens = [];
    }

    public function sessionsOpened(): int
    {
        return $this->sessionsOpened;
    }

    /** Run something while a pull is between reading the list and reading the feed, as an overlapping pull would. */
    public function beforeNextFeedResponse(Closure $callback): void
    {
        $this->beforeNextFeedResponse = $callback;
    }

    public function respond(Request $request): PromiseInterface
    {
        $path = rawurldecode((string) parse_url($request->url(), PHP_URL_PATH));
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        if (str_ends_with($path, '/v1/sessions')) {
            return $this->openSession();
        }

        if (! $this->isAuthenticated($request)) {
            return Http::response(['message' => 'Could not authenticate with the provided credentials.', 'code' => 401.2], 401);
        }

        $form = preg_quote("/v1/projects/{$this->projectId}/forms/{$this->formId}", '#');

        return match (true) {
            preg_match("#{$form}\.svc/Submissions$#", $path) === 1 => $this->feed($query),
            preg_match("#{$form}/submissions$#", $path) === 1 => $this->listing($query),
            preg_match("#{$form}/submissions/([^/]+)$#", $path, $found) === 1 => $this->single($found[1], $request->hasHeader('X-Extended-Metadata', 'true')),
            preg_match("#{$form}/submissions/([^/]+)/attachments$#", $path, $found) === 1 => $this->attachments($found[1]),
            preg_match("#{$form}/submissions/([^/]+)/attachments/([^/]+)$#", $path, $found) === 1 => $this->attachment($found[1], $found[2]),
            default => Http::response(['message' => "not faked: {$request->method()} {$request->url()}"], 404),
        };
    }

    private function openSession(): PromiseInterface
    {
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

    /** @param  array<string, mixed>  $query */
    private function listing(array $query): PromiseInterface
    {
        $wantsDeleted = ($query['deleted'] ?? 'false') === 'true';

        $rows = collect($this->newestFirst())
            ->filter(fn (array $submission) => ($submission['deletedAt'] !== null) === $wantsDeleted)
            ->map(fn (array $submission) => $this->listRow($submission, extended: false))
            ->values()
            ->all();

        return Http::response($rows, 200);
    }

    private function single(string $instanceId, bool $extended): PromiseInterface
    {
        $submission = $this->submissions[$instanceId] ?? null;

        if ($submission === null || $submission['deletedAt'] !== null) {
            return $this->notFound();
        }

        return Http::response($this->listRow($submission, $extended), 200);
    }

    /** @param  array<string, mixed>  $query */
    private function feed(array $query): PromiseInterface
    {
        if ($this->beforeNextFeedResponse !== null) {
            $callback = $this->beforeNextFeedResponse;
            $this->beforeNextFeedResponse = null;
            $callback();
        }

        $clauses = $this->parseFilter($query['$filter'] ?? '');

        if ($clauses === null) {
            return Http::response(['message' => 'The requested feature $filter expression is not supported by this server.', 'code' => 501.5], 501);
        }

        $asksForDeleted = collect($clauses)->contains(fn (array $clause) => $clause['field'] === 'deletedAt');
        $expand = ($query['$expand'] ?? null) === '*';

        $rows = collect($this->newestFirst())
            ->filter(fn (array $submission) => $asksForDeleted || $submission['deletedAt'] === null)
            ->filter(fn (array $submission) => $this->matchesFilter($this->system($submission), $clauses))
            ->map(fn (array $submission) => $this->feedRow($submission, $expand))
            ->values()
            ->all();

        return Http::response([
            '@odata.context' => "https://odk.test/v1/projects/{$this->projectId}/forms/{$this->formId}.svc/\$metadata#Submissions",
            'value' => $rows,
        ], 200);
    }

    private function attachments(string $instanceId): PromiseInterface
    {
        $submission = $this->submissions[$instanceId] ?? null;

        if ($submission === null || $submission['deletedAt'] !== null) {
            return $this->notFound();
        }

        $rows = collect($submission['attachments'])
            ->map(fn (?string $bytes, string $name) => ['name' => $name, 'exists' => $bytes !== null])
            ->values()
            ->all();

        return Http::response($rows, 200);
    }

    private function attachment(string $instanceId, string $name): PromiseInterface
    {
        $bytes = $this->submissions[$instanceId]['attachments'][$name] ?? null;

        if ($bytes === null) {
            return $this->notFound();
        }

        return Http::response($bytes, 200, ['Content-Type' => 'image/jpeg']);
    }

    private function notFound(): PromiseInterface
    {
        return Http::response(['message' => 'Could not find the resource you were looking for.', 'code' => 404.1], 404);
    }

    /** @return array<int, array<string, mixed>> */
    private function newestFirst(): array
    {
        return collect($this->submissions)
            ->sortByDesc('createdAt')
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $submission
     * @return array<string, mixed>
     */
    private function listRow(array $submission, bool $extended): array
    {
        $submitter = [
            'id' => 5,
            'type' => 'field_key',
            'displayName' => 'Field Worker',
            'createdAt' => '2026-05-01T08:00:00.000Z',
            'updatedAt' => null,
            'deletedAt' => null,
        ];

        return [
            'instanceId' => $submission['instanceId'],
            'submitterId' => 5,
            'deviceId' => 'collect:synthetic-device',
            'createdAt' => $submission['createdAt'],
            'updatedAt' => $submission['updatedAt'],
            'reviewState' => $submission['reviewState'],
            'userAgent' => 'synthetic-collect/1.0',
            'deletedAt' => $submission['deletedAt'],
            ...($extended ? ['submitter' => $submitter] : []),
            'currentVersion' => [
                'submitterId' => 5,
                'createdAt' => $submission['versionCreatedAt'],
                'instanceName' => null,
                'instanceId' => $submission['currentInstanceId'],
                'current' => true,
                'deviceId' => 'collect:synthetic-device',
                'userAgent' => 'synthetic-collect/1.0',
                ...($extended ? ['submitter' => $submitter] : []),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $submission
     * @return array<string, mixed>
     */
    private function feedRow(array $submission, bool $expand): array
    {
        return [
            '__id' => $submission['instanceId'],
            '__system' => $this->system($submission),
            'meta' => ['instanceID' => $submission['currentInstanceId']],
            ...$this->withRepeats($submission['answers'], $submission['instanceId'], "Submissions('{$submission['instanceId']}')", $expand),
        ];
    }

    /**
     * @param  array<string, mixed>  $submission
     * @return array<string, mixed>
     */
    private function system(array $submission): array
    {
        return [
            'submissionDate' => $submission['createdAt'],
            'updatedAt' => $submission['updatedAt'],
            'submitterId' => '5',
            'submitterName' => 'Field Worker',
            'attachmentsPresent' => count(array_filter($submission['attachments'], fn (?string $bytes) => $bytes !== null)),
            'attachmentsExpected' => count($submission['attachments']),
            'status' => null,
            'reviewState' => $submission['reviewState'],
            'deviceId' => 'collect:synthetic-device',
            'edits' => $submission['edits'],
            'formVersion' => $submission['formVersion'],
            'deletedAt' => $submission['deletedAt'],
        ];
    }

    /**
     * Repeats come back as a navigation link, plus (only with `$expand=*`) the instances, each with its own `__id`.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function withRepeats(array $fields, string $parentId, string $parentLink, bool $expand): array
    {
        $row = [];

        foreach ($fields as $name => $value) {
            if (! $this->isRepeat($value)) {
                $row[$name] = $value;

                continue;
            }

            $row["{$name}@odata.navigationLink"] = "{$parentLink}/{$name}";

            if (! $expand) {
                continue;
            }

            $row[$name] = [];

            foreach ($value as $position => $instance) {
                $repeatId = sha1("{$parentId}/{$name}/{$position}");

                $row[$name][] = [
                    ...$this->withRepeats($instance, $repeatId, "{$parentLink}/{$name}('{$repeatId}')", $expand),
                    '__id' => $repeatId,
                ];
            }
        }

        return $row;
    }

    private function isRepeat(mixed $value): bool
    {
        if (! is_array($value) || $value === []) {
            return false;
        }

        if (! array_is_list($value)) {
            return false;
        }

        return is_array($value[0]);
    }

    /**
     * Central filters the feed on `__system` fields only; anything else is a 501.5 (null here).
     *
     * @return ?array<int, array{field: string, operator: string, value: ?string}>
     */
    private function parseFilter(string $filter): ?array
    {
        if (trim($filter) === '') {
            return [];
        }

        $clauses = [];

        foreach (explode(' and ', $filter) as $expression) {
            $matched = preg_match('#^__system/(submissionDate|updatedAt|deletedAt|reviewState) (eq|ne|gt|ge|lt|le) (.+)$#', trim($expression), $found);

            if ($matched !== 1) {
                return null;
            }

            $clauses[] = [
                'field' => $found[1],
                'operator' => $found[2],
                'value' => $found[3] === 'null' ? null : trim($found[3], "'"),
            ];
        }

        return $clauses;
    }

    /**
     * @param  array<string, mixed>  $system
     * @param  array<int, array{field: string, operator: string, value: ?string}>  $clauses
     */
    private function matchesFilter(array $system, array $clauses): bool
    {
        foreach ($clauses as $clause) {
            $actual = $system[$clause['field']];
            $expected = $clause['value'];

            if ($clause['field'] !== 'reviewState') {
                $actual = $actual === null ? null : CarbonImmutable::parse($actual)->getPreciseTimestamp();
                $expected = $expected === null ? null : CarbonImmutable::parse($expected)->getPreciseTimestamp();
            }

            $matches = match (true) {
                $clause['operator'] === 'eq' => $actual === $expected,
                $clause['operator'] === 'ne' => $actual !== $expected,
                $actual === null, $expected === null => false,
                $clause['operator'] === 'gt' => $actual > $expected,
                $clause['operator'] === 'ge' => $actual >= $expected,
                $clause['operator'] === 'lt' => $actual < $expected,
                default => $actual <= $expected,
            };

            if (! $matches) {
                return false;
            }
        }

        return true;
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
