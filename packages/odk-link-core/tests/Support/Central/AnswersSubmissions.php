<?php

namespace Stats4sd\OdkLink\Core\Tests\Support\Central;

use Carbon\CarbonImmutable;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;

/**
 * Submissions of published forms: the REST list, the OData feed, review, deletion and attachments.
 *
 * Every behaviour here was recorded on ODK Central v2026.3.1 except the `$skiptoken` format and the
 * bodies of the review `PATCH` and of `DELETE`, which are documented. Submissions arrive through
 * `submit()` and are edited through `edit()`: uploading submission XML is not faked.
 */
trait AnswersSubmissions
{
    /** @var array<string, array<string, array<string, mixed>>> keyed by "<projectId>/<xmlFormId>", then by instance id */
    private array $submissions = [];

    private ?string $currentForm = null;

    private ?Closure $beforeNextFeedResponse = null;

    /** Choose the form that `submit()`, `edit()`, `review()`, `delete()` and `uploadAttachment()` act on. */
    public function useForm(int $projectId, string $xmlFormId): static
    {
        if (! isset($this->forms["{$projectId}/{$xmlFormId}"])) {
            throw new LogicException("FakeOdkCentral has no form [{$xmlFormId}] in project [{$projectId}].");
        }

        $this->currentForm = "{$projectId}/{$xmlFormId}";

        return $this;
    }

    /**
     * @param  array<string, mixed>  $answers  form fields as the feed nests them; a repeat is a list of instances, and `[]` is a repeat with none
     * @param  ?string  $formVersion  defaults to the version live at this moment
     * @param  array<string, ?string>  $attachments  file name => bytes, or null for a file the device has not uploaded yet
     */
    public function submit(string $instanceId, array $answers, ?string $formVersion = null, array $attachments = []): void
    {
        $form = $this->forms[$this->targetForm()];

        $this->submissions[$this->targetForm()][$instanceId] = [
            'instanceId' => $instanceId,
            'currentInstanceId' => $instanceId,
            'answers' => $answers,
            'formVersion' => $formVersion ?? end($form['versions'])['version'],
            'createdAt' => $this->tick(),
            'versionCreatedAt' => $this->timestamp(),
            'updatedAt' => null,
            'deletedAt' => null,
            'reviewState' => null,
            'edits' => 0,
            'attachments' => $attachments,
        ];
    }

    /**
     * An edit as Enketo or Collect send it: same logical submission, new instance id.
     *
     * @param  array<string, mixed>  $answers
     */
    public function edit(string $instanceId, array $answers): string
    {
        $submission = $this->submissions[$this->targetForm()][$instanceId];
        $edits = $submission['edits'] + 1;
        $editedAt = $this->tick();

        $this->submissions[$this->targetForm()][$instanceId] = [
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
        $this->submissions[$this->targetForm()][$instanceId]['reviewState'] = $reviewState;
        $this->submissions[$this->targetForm()][$instanceId]['updatedAt'] = $this->tick();
    }

    public function delete(string $instanceId): void
    {
        $this->submissions[$this->targetForm()][$instanceId]['deletedAt'] = $this->tick();
    }

    public function uploadAttachment(string $instanceId, string $name, string $bytes): void
    {
        if (! array_key_exists($name, $this->submissions[$this->targetForm()][$instanceId]['attachments'])) {
            throw new LogicException("ODK Central refuses an attachment the submission does not expect: {$name}");
        }

        $this->submissions[$this->targetForm()][$instanceId]['attachments'][$name] = $bytes;
    }

    /** Run something while a pull is between reading the list and reading the feed, as an overlapping pull would. */
    public function beforeNextFeedResponse(Closure $callback): void
    {
        $this->beforeNextFeedResponse = $callback;
    }

    private function targetForm(): string
    {
        return $this->currentForm ?? throw new LogicException('FakeOdkCentral has no current form: construct it with a project and form, or call useForm().');
    }

    /** @return array<int, array{string, string, callable}> */
    private function submissionRoutes(): array
    {
        $form = '/projects/(\d+)/forms/([^/]+)';
        $one = "{$form}/submissions/([^/]+)";

        return [
            ['GET', '#^/projects/(\d+)/forms/(.+)\.svc/Submissions$#', fn (Request $request, array $query, $project, $id) => $this->withPublished($project, $id, fn () => $this->feed("{$project}/{$id}", $request, $query))],
            ['GET', "#^{$form}/submissions$#", fn ($request, array $query, $project, $id) => $this->withPublished($project, $id, fn () => $this->listing("{$project}/{$id}", $query))],
            ['GET', "#^{$one}$#", fn (Request $request, $query, $project, $id, $instance) => $this->withSubmission($project, $id, $instance, fn (array $found) => $this->json($this->listRow($found, $request->hasHeader('X-Extended-Metadata', 'true'))))],
            ['PATCH', "#^{$one}$#", fn (Request $request, $query, $project, $id, $instance) => $this->withSubmission($project, $id, $instance, fn () => $this->reviewOverRest("{$project}/{$id}", $instance, $request))],
            ['DELETE', "#^{$one}$#", fn ($request, $query, $project, $id, $instance) => $this->withSubmission($project, $id, $instance, fn () => $this->deleteOverRest("{$project}/{$id}", $instance))],
            ['GET', "#^{$one}/attachments$#", fn ($request, $query, $project, $id, $instance) => $this->withSubmission($project, $id, $instance, fn (array $found) => $this->attachments($found))],
            ['GET', "#^{$one}/attachments/([^/]+)$#", fn ($request, $query, $project, $id, $instance, $name) => $this->withSubmission($project, $id, $instance, fn (array $found) => $this->attachment($found, $name))],
        ];
    }

    /** @param  callable(array<string, mixed>): PromiseInterface  $then */
    private function withSubmission(int | string $projectId, string $xmlFormId, string $instanceId, callable $then): PromiseInterface
    {
        return $this->withPublished($projectId, $xmlFormId, function () use ($projectId, $xmlFormId, $instanceId, $then) {
            $submission = $this->submissions["{$projectId}/{$xmlFormId}"][$instanceId] ?? null;

            return $submission === null || $submission['deletedAt'] !== null ? $this->notFound() : $then($submission);
        });
    }

    /** @param  array<string, mixed>  $query */
    private function listing(string $key, array $query): PromiseInterface
    {
        $wantsDeleted = ($query['deleted'] ?? 'false') === 'true';

        $rows = collect($this->newestFirst($key))
            ->filter(fn (array $submission) => ($submission['deletedAt'] !== null) === $wantsDeleted)
            ->map(fn (array $submission) => $this->listRow($submission, extended: false))
            ->values()
            ->all();

        return $this->json($rows);
    }

    private function reviewOverRest(string $key, string $instanceId, Request $request): PromiseInterface
    {
        $this->submissions[$key][$instanceId]['reviewState'] = $request['reviewState'];
        $this->submissions[$key][$instanceId]['updatedAt'] = $this->tick();

        return $this->json($this->listRow($this->submissions[$key][$instanceId], extended: false));
    }

    private function deleteOverRest(string $key, string $instanceId): PromiseInterface
    {
        $this->submissions[$key][$instanceId]['deletedAt'] = $this->tick();

        return $this->success();
    }

    /**
     * The OData feed. Paging is Central's: `$skip` is an offset, and a page cut short by `$top`
     * carries an `@odata.nextLink` whose `$skiptoken` resumes after the last row served, so rows
     * that arrive or vanish between pages neither repeat nor shift the next page.
     *
     * @param  array<string, mixed>  $query
     */
    private function feed(string $key, Request $request, array $query): PromiseInterface
    {
        if ($this->beforeNextFeedResponse !== null) {
            $callback = $this->beforeNextFeedResponse;
            $this->beforeNextFeedResponse = null;
            $callback();
        }

        $clauses = $this->parseFilter($query['$filter'] ?? '');

        if ($clauses === null) {
            return $this->problem(501.5, 'The requested feature $filter expression is not supported by this server.');
        }

        $asksForDeleted = collect($clauses)->contains(fn (array $clause) => $clause['field'] === 'deletedAt');

        $matching = collect($this->newestFirst($key))
            ->filter(fn (array $submission) => $asksForDeleted || $submission['deletedAt'] === null)
            ->filter(fn (array $submission) => $this->matchesFilter($this->system($submission), $clauses))
            ->values();

        $remaining = isset($query['$skiptoken'])
            ? $this->after($this->newestFirst($key), $matching->all(), $this->instanceIdIn($query['$skiptoken']))
            : $matching->slice((int) ($query['$skip'] ?? 0))->values()->all();

        $top = isset($query['$top']) ? (int) $query['$top'] : null;
        $page = $top === null ? $remaining : array_slice($remaining, 0, $top);

        $rows = array_map(
            fn (array $submission) => $this->selected($this->feedRow($submission, ($query['$expand'] ?? null) === '*', ($query['$wkt'] ?? 'false') === 'true'), $query['$select'] ?? null),
            $page,
        );

        return $this->json([
            '@odata.context' => "{$this->serviceRoot($request)}/\$metadata#Submissions",
            ...(($query['$count'] ?? 'false') === 'true' ? ['@odata.count' => $matching->count()] : []),
            // `$top=0` asks for the count alone; whether Central then sends a next link is not recorded, and none is given here.
            ...($page !== [] && count($page) < count($remaining) ? ['@odata.nextLink' => $this->nextLink($request, $query, end($page)['instanceId'])] : []),
            'value' => $rows,
        ]);
    }

    private function serviceRoot(Request $request): string
    {
        return preg_replace('#/Submissions(\?.*)?$#', '', $request->url());
    }

    /** @param  array<string, mixed>  $query */
    private function nextLink(Request $request, array $query, string $lastInstanceId): string
    {
        unset($query['$skip'], $query['$skiptoken']);

        $query['$skiptoken'] = '01' . base64_encode((string) json_encode(['instanceId' => $lastInstanceId]));

        return "{$this->serviceRoot($request)}/Submissions?" . http_build_query($query);
    }

    private function instanceIdIn(string $skiptoken): string
    {
        return json_decode((string) base64_decode(substr($skiptoken, 2)), true)['instanceId'];
    }

    /**
     * The matching rows that sort after one instance, which may itself no longer match.
     *
     * @param  array<int, array<string, mixed>>  $all
     * @param  array<int, array<string, mixed>>  $matching
     * @return array<int, array<string, mixed>>
     */
    private function after(array $all, array $matching, string $instanceId): array
    {
        $later = array_slice(array_column($all, 'instanceId'), array_search($instanceId, array_column($all, 'instanceId'), true) + 1);

        return array_values(array_filter($matching, fn (array $submission) => in_array($submission['instanceId'], $later, true)));
    }

    /**
     * `$select` takes top-level properties and `__system/<field>` paths.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function selected(array $row, ?string $select): array
    {
        if ($select === null || trim($select) === '' || trim($select) === '*') {
            return $row;
        }

        $selected = [];

        foreach (array_map('trim', explode(',', $select)) as $property) {
            if (str_starts_with($property, '__system/')) {
                $selected['__system'][substr($property, 9)] = $row['__system'][substr($property, 9)];

                continue;
            }

            if (array_key_exists($property, $row)) {
                $selected[$property] = $row[$property];
            }
        }

        return $selected;
    }

    /** @param  array<string, mixed>  $submission */
    private function attachments(array $submission): PromiseInterface
    {
        $rows = collect($submission['attachments'])
            ->map(fn (?string $bytes, string $name) => ['name' => $name, 'exists' => $bytes !== null])
            ->values()
            ->all();

        return $this->json($rows);
    }

    /** @param  array<string, mixed>  $submission */
    private function attachment(array $submission, string $name): PromiseInterface
    {
        $bytes = $submission['attachments'][$name] ?? null;

        return $bytes === null ? $this->notFound() : Http::response($bytes, 200, ['Content-Type' => 'image/jpeg']);
    }

    /** @return array<int, array<string, mixed>> */
    private function newestFirst(string $key): array
    {
        return collect($this->submissions[$key] ?? [])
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
    private function feedRow(array $submission, bool $expand, bool $wkt): array
    {
        return [
            '__id' => $submission['instanceId'],
            '__system' => $this->system($submission),
            'meta' => ['instanceID' => $submission['currentInstanceId']],
            ...$this->withRepeats($submission['answers'], $submission['instanceId'], "Submissions('{$submission['instanceId']}')", $expand, $wkt),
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
     * Repeats come back as a navigation link, plus (only with `$expand=*`) the instances, each with
     * its own `__id`. A repeat with no instances has no key at all.
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function withRepeats(array $fields, string $parentId, string $parentLink, bool $expand, bool $wkt): array
    {
        $row = [];

        foreach ($fields as $name => $value) {
            if ($value === []) {
                continue;
            }

            if (! $this->isRepeat($value)) {
                $row[$name] = $wkt ? $this->asWkt($value) : $value;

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
                    ...$this->withRepeats($instance, $repeatId, "{$parentLink}/{$name}('{$repeatId}')", $expand, $wkt),
                    '__id' => $repeatId,
                ];
            }
        }

        return $row;
    }

    private function isRepeat(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && is_array($value[0] ?? null);
    }

    /** With `$wkt=true` a point is `POINT (lon lat alt)` and its accuracy is lost. */
    private function asWkt(mixed $value): mixed
    {
        if (! is_array($value) || ($value['type'] ?? null) !== 'Point') {
            return $value;
        }

        return 'POINT (' . implode(' ', $value['coordinates']) . ')';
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
}
