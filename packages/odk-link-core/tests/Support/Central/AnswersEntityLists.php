<?php

namespace Stats4sd\OdkLink\Core\Tests\Support\Central;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use LogicException;

/**
 * Entity lists (Central calls them datasets), their properties and entities with versions.
 *
 * Nothing here was recorded by the review beyond how a list is linked to a form attachment (see
 * AnswersForms). Bodies and the 409.3, 409.15 and 400.2 answers follow the API reference. Where the
 * reference does not give Central's answer (an undeclared property), the fake throws instead.
 */
trait AnswersEntityLists
{
    /** @var array<string, array<string, mixed>> keyed by "<projectId>/<name>" */
    private array $entityLists = [];

    /** @param  array<int, string>  $properties */
    public function hasEntityList(int $projectId, string $name, array $properties = []): static
    {
        $createdAt = $this->tick();

        $this->entityLists["{$projectId}/{$name}"] = [
            'name' => $name,
            'createdAt' => $createdAt,
            'projectId' => $projectId,
            'approvalRequired' => false,
            'properties' => array_fill_keys($properties, $createdAt),
            'entities' => [],
        ];

        return $this;
    }

    /**
     * An entity already on Central that the platform did not put there, as a submission creates one.
     *
     * @param  array<string, string>  $data
     */
    public function hasEntity(int $projectId, string $listName, string $uuid, string $label, array $data = []): static
    {
        $this->storeEntity("{$projectId}/{$listName}", $uuid, $label, $data, creatorId: 5);

        return $this;
    }

    /** @return array<int, array{string, string, callable}> */
    private function entityListRoutes(): array
    {
        $list = '/projects/(\d+)/datasets/([^/]+)';

        return [
            ['GET', '#^/projects/(\d+)/datasets$#', fn ($request, $query, $project) => $this->withProject($project, fn () => $this->listEntityLists((int) $project))],
            ['POST', '#^/projects/(\d+)/datasets$#', fn (Request $request, $query, $project) => $this->withProject($project, fn () => $this->createEntityList((int) $project, $request))],
            ['GET', '#^/projects/(\d+)/datasets/(.+)\.svc/Entities$#', fn (Request $request, array $query, $project, $name) => $this->withEntityList($project, $name, fn (array $found) => $this->entityFeed($found, $request, $query))],
            ['GET', "#^{$list}$#", fn ($request, $query, $project, $name) => $this->withEntityList($project, $name, fn (array $found) => $this->json($this->entityListBody($found, detailed: true)))],
            ['POST', "#^{$list}/properties$#", fn (Request $request, $query, $project, $name) => $this->withEntityList($project, $name, fn () => $this->addProperty("{$project}/{$name}", (string) $request['name']))],
            ['GET', "#^{$list}/entities$#", fn ($request, $query, $project, $name) => $this->withEntityList($project, $name, fn (array $found) => $this->listEntities($found))],
            ['POST', "#^{$list}/entities$#", fn (Request $request, $query, $project, $name) => $this->withEntityList($project, $name, fn () => $this->createEntities("{$project}/{$name}", $request))],
            ['GET', "#^{$list}/entities/([^/]+)$#", fn ($request, $query, $project, $name, $uuid) => $this->withEntity($project, $name, $uuid, fn (array $found) => $this->json($this->entityBody($found, withData: true)))],
            ['PATCH', "#^{$list}/entities/([^/]+)$#", fn (Request $request, array $query, $project, $name, $uuid) => $this->withEntity($project, $name, $uuid, fn () => $this->updateEntity("{$project}/{$name}", $uuid, $request, $query))],
            ['DELETE', "#^{$list}/entities/([^/]+)$#", fn ($request, $query, $project, $name, $uuid) => $this->withEntity($project, $name, $uuid, fn () => $this->deleteEntity("{$project}/{$name}", $uuid))],
        ];
    }

    /** The entity list a form attachment such as `farms.csv` would be served from, if the project has it. */
    private function entityListFor(int $projectId, string $attachmentName): ?string
    {
        if (! str_ends_with($attachmentName, '.csv')) {
            return null;
        }

        $name = substr($attachmentName, 0, -4);

        return isset($this->entityLists["{$projectId}/{$name}"]) ? $name : null;
    }

    /** @param  callable(array<string, mixed>): PromiseInterface  $then */
    private function withEntityList(int | string $projectId, string $name, callable $then): PromiseInterface
    {
        $entityList = $this->entityLists["{$projectId}/{$name}"] ?? null;

        return $entityList === null || ! isset($this->projects[(int) $projectId]) ? $this->notFound() : $then($entityList);
    }

    /** @param  callable(array<string, mixed>): PromiseInterface  $then */
    private function withEntity(int | string $projectId, string $name, string $uuid, callable $then): PromiseInterface
    {
        return $this->withEntityList($projectId, $name, function (array $entityList) use ($uuid, $then) {
            $entity = $entityList['entities'][$uuid] ?? null;

            return $entity === null || $entity['deletedAt'] !== null ? $this->notFound() : $then($entity);
        });
    }

    private function listEntityLists(int $projectId): PromiseInterface
    {
        $lists = array_filter($this->entityLists, fn (array $entityList) => $entityList['projectId'] === $projectId);

        return $this->json(array_values(array_map(fn (array $entityList) => $this->entityListBody($entityList, detailed: false), $lists)));
    }

    private function createEntityList(int $projectId, Request $request): PromiseInterface
    {
        $name = (string) $request['name'];

        if (isset($this->entityLists["{$projectId}/{$name}"])) {
            return $this->alreadyExists(['name' => $name, 'projectId' => (string) $projectId], 'datasets');
        }

        $this->hasEntityList($projectId, $name);
        $this->entityLists["{$projectId}/{$name}"]['approvalRequired'] = (bool) ($request['approvalRequired'] ?? false);

        return $this->json($this->entityListBody($this->entityLists["{$projectId}/{$name}"], detailed: true));
    }

    private function addProperty(string $key, string $property): PromiseInterface
    {
        if (array_key_exists($property, $this->entityLists[$key]['properties'])) {
            return $this->alreadyExists(['name' => $property, 'datasetId' => $this->entityLists[$key]['name']], 'ds_properties');
        }

        $this->entityLists[$key]['properties'][$property] = $this->tick();

        return $this->success();
    }

    /**
     * @param  array<string, mixed>  $entityList
     * @return array<string, mixed>
     */
    private function entityListBody(array $entityList, bool $detailed): array
    {
        $body = [
            'name' => $entityList['name'],
            'createdAt' => $entityList['createdAt'],
            'projectId' => $entityList['projectId'],
            'approvalRequired' => $entityList['approvalRequired'],
        ];

        if (! $detailed) {
            return $body;
        }

        $properties = [];

        foreach ($entityList['properties'] as $property => $publishedAt) {
            $properties[] = ['name' => $property, 'publishedAt' => $publishedAt, 'odataName' => $property, 'forms' => []];
        }

        return [...$body, 'properties' => $properties, 'linkedForms' => $this->formsLinkedTo($entityList), 'sourceForms' => []];
    }

    /**
     * @param  array<string, mixed>  $entityList
     * @return array<int, array{xmlFormId: string, name: ?string}>
     */
    private function formsLinkedTo(array $entityList): array
    {
        $linked = [];

        foreach ($this->forms as $form) {
            $definition = $form['versions'] === [] ? null : end($form['versions']);

            if ($form['projectId'] === $entityList['projectId'] && ($definition['attachments']["{$entityList['name']}.csv"]['dataset'] ?? false)) {
                $linked[] = ['xmlFormId' => $form['xmlFormId'], 'name' => $definition['name']];
            }
        }

        return $linked;
    }

    /** @param  array<string, mixed>  $entityList */
    private function listEntities(array $entityList): PromiseInterface
    {
        $entities = array_filter($entityList['entities'], fn (array $entity) => $entity['deletedAt'] === null);

        return $this->json(array_values(array_map(fn (array $entity) => $this->entityBody($entity, withData: false), $entities)));
    }

    /** One entity (`uuid`, `label`, `data`) or a bulk request (`entities`, `source`). */
    private function createEntities(string $key, Request $request): PromiseInterface
    {
        $isBulk = array_key_exists('entities', $request->data());
        $incoming = $isBulk ? $request['entities'] : [$request->data()];

        foreach ($incoming as $entity) {
            if (isset($entity['uuid'], $this->entityLists[$key]['entities'][$entity['uuid']])) {
                return $this->alreadyExists(['uuid' => $entity['uuid']], 'entities');
            }
        }

        $uuid = null;

        foreach ($incoming as $entity) {
            $uuid = $entity['uuid'] ?? sprintf('00000000-0000-4000-8000-%012d', $this->nextActorId());

            $this->storeEntity($key, $uuid, (string) $entity['label'], $entity['data'] ?? [], creatorId: 1);
        }

        return $isBulk ? $this->success() : $this->json($this->entityBody($this->entityLists[$key]['entities'][$uuid], withData: true));
    }

    /** @param  array<string, mixed>  $query */
    private function updateEntity(string $key, string $uuid, Request $request, array $query): PromiseInterface
    {
        $entity = $this->entityLists[$key]['entities'][$uuid];
        $current = end($entity['versions']);
        $isForced = ($query['force'] ?? 'false') === 'true';

        if (! $isForced && ! isset($query['baseVersion'])) {
            return $this->problem(400.2, 'Required parameter baseVersion missing.', ['field' => 'baseVersion']);
        }

        if (! $isForced && (int) $query['baseVersion'] !== $current['version']) {
            return $this->problem(409.15, "Current version of the Entity is '{$current['version']}' and you specified '{$query['baseVersion']}'.");
        }

        $data = [...$current['data'], ...array_map('strval', $request['data'] ?? [])];
        $this->assertDeclared($key, $data);
        $updatedAt = $this->tick();

        $this->entityLists[$key]['entities'][$uuid]['updatedAt'] = $updatedAt;
        $this->entityLists[$key]['entities'][$uuid]['versions'][] = [
            'label' => $request['label'] ?? $current['label'],
            'data' => $data,
            'version' => $current['version'] + 1,
            'baseVersion' => $current['version'],
            'createdAt' => $updatedAt,
            'creatorId' => 1,
        ];

        return $this->json($this->entityBody($this->entityLists[$key]['entities'][$uuid], withData: true));
    }

    private function deleteEntity(string $key, string $uuid): PromiseInterface
    {
        $this->entityLists[$key]['entities'][$uuid]['deletedAt'] = $this->tick();

        return $this->success();
    }

    /** @param  array<string, mixed>  $data */
    private function storeEntity(string $key, string $uuid, string $label, array $data, int $creatorId): void
    {
        if (! isset($this->entityLists[$key])) {
            throw new LogicException("FakeOdkCentral has no entity list [{$key}].");
        }

        $data = array_map('strval', $data);
        $this->assertDeclared($key, $data);
        $createdAt = $this->tick();

        $this->entityLists[$key]['entities'][$uuid] = [
            'uuid' => $uuid,
            'createdAt' => $createdAt,
            'creatorId' => $creatorId,
            'updatedAt' => null,
            'deletedAt' => null,
            'versions' => [[
                'label' => $label,
                'data' => $data,
                'version' => 1,
                'baseVersion' => null,
                'createdAt' => $createdAt,
                'creatorId' => $creatorId,
            ]],
        ];
    }

    /** @param  array<string, string>  $data */
    private function assertDeclared(string $key, array $data): void
    {
        $undeclared = array_diff(array_keys($data), array_keys($this->entityLists[$key]['properties']));

        if ($undeclared !== []) {
            throw new LogicException('FakeOdkCentral: Central refuses entity properties the list does not declare (' . implode(', ', $undeclared) . '); its answer was not recorded.');
        }
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return array<string, mixed>
     */
    private function entityBody(array $entity, bool $withData): array
    {
        $current = end($entity['versions']);

        return [
            'uuid' => $entity['uuid'],
            'createdAt' => $entity['createdAt'],
            'creatorId' => $entity['creatorId'],
            'updatedAt' => $entity['updatedAt'],
            'deletedAt' => $entity['deletedAt'],
            'conflict' => null,
            'currentVersion' => [
                'createdAt' => $current['createdAt'],
                'current' => true,
                'label' => $current['label'],
                'creatorId' => $current['creatorId'],
                'userAgent' => 'synthetic-client/1.0',
                'version' => $current['version'],
                'baseVersion' => $current['baseVersion'],
                'conflictingProperties' => null,
                ...($withData ? ['data' => $current['data']] : []),
            ],
        ];
    }

    /**
     * The OData entity feed, with `$top`, `$skip` and `$count`. `$filter` is not faked.
     *
     * @param  array<string, mixed>  $entityList
     * @param  array<string, mixed>  $query
     */
    private function entityFeed(array $entityList, Request $request, array $query): PromiseInterface
    {
        if (isset($query['$filter'])) {
            throw new LogicException('FakeOdkCentral does not fake $filter on the entity feed.');
        }

        $entities = array_values(array_filter($entityList['entities'], fn (array $entity) => $entity['deletedAt'] === null));
        $page = array_slice($entities, (int) ($query['$skip'] ?? 0), isset($query['$top']) ? (int) $query['$top'] : null);

        $rows = array_map(function (array $entity) {
            $current = end($entity['versions']);

            return [
                '__id' => $entity['uuid'],
                'label' => $current['label'],
                '__system' => [
                    'createdAt' => $entity['createdAt'],
                    'creatorId' => (string) $entity['creatorId'],
                    'creatorName' => $entity['creatorId'] === 5 ? 'Field Worker' : 'Synthetic Platform Account',
                    'updates' => $current['version'] - 1,
                    'updatedAt' => $entity['updatedAt'],
                    'version' => $current['version'],
                    'conflict' => null,
                ],
                ...$current['data'],
            ];
        }, $page);

        return $this->json([
            '@odata.context' => preg_replace('#/Entities(\?.*)?$#', '', $request->url()) . '/$metadata#Entities',
            ...(($query['$count'] ?? 'false') === 'true' ? ['@odata.count' => count($entities)] : []),
            'value' => $rows,
        ]);
    }
}
