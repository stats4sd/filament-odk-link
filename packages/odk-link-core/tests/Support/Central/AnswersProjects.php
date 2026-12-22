<?php

namespace Stats4sd\OdkLink\Core\Tests\Support\Central;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;

/**
 * Projects, app users and role assignments.
 *
 * Recorded on ODK Central v2026.3.1 (review round 2, and the real-Central suite of C5 on 2026-12-22): roles
 * are addressed by system name, a form-level `app-user` assignment is what Collect needs, and a revoked app
 * user's key is refused with 403. The body of a project differs by route: the answer to its creation carries
 * `acteeId`, each project of the list carries the `verbs` the account has on it, a single read carries
 * neither, and `archived` is null until a project is archived. A new app user is answered with its `csrf`
 * and `expiresAt` as well as its token; the list has the token only, null once "Revoke access" was used.
 * The actors of `…/assignments/app-user` come without a token. Project-level assignments and the `PATCH` of a
 * project are documented, not recorded.
 */
trait AnswersProjects
{
    /**
     * Role ids are deliberately unlike a real install's: a client must use the system name.
     *
     * @var array<string, int>
     */
    private array $roleIds = ['admin' => 21, 'manager' => 22, 'viewer' => 23, 'formfill' => 24, 'app-user' => 25];

    /**
     * What the account may do on a project, as each project of the list says. A sample of an administrator's.
     *
     * @var list<string>
     */
    private const array AccountVerbs = ['assignment.create', 'assignment.delete', 'assignment.list', 'field_key.create', 'field_key.delete', 'field_key.list', 'form.create', 'form.delete', 'form.list', 'form.read', 'form.update', 'project.delete', 'project.read', 'project.update', 'submission.list', 'submission.read'];

    /** @var array<int, array<string, mixed>> */
    private array $projects = [];

    /** @var array<int, array<string, mixed>> */
    private array $appUsers = [];

    /** @var array<int, array{projectId: int, xmlFormId: ?string, roleId: int, actorId: int}> */
    private array $assignments = [];

    private int $lastProjectId = 0;

    public function hasProject(int $id, string $name = 'Synthetic Project'): static
    {
        $this->projects[$id] = [
            'id' => $id,
            'name' => $name,
            'description' => null,
            'archived' => null,
            'keyId' => null,
            'createdAt' => $this->tick(),
            'updatedAt' => null,
            'deletedAt' => null,
        ];

        $this->lastProjectId = max($this->lastProjectId, $id);

        return $this;
    }

    /**
     * What "Revoke access" does in ODK Central: the app user's session is ended, so its token is gone, and
     * the app user itself is still listed, with a null token. Recorded on ODK Central v2026.3.1.
     */
    public function endAppUserSession(int $actorId): static
    {
        $this->appUsers[$actorId]['token'] = null;

        return $this;
    }

    public function roleId(string $systemName): int
    {
        return $this->roleIds[$systemName];
    }

    /** @return array<int, string> the system names of the roles an actor holds on the project itself */
    public function projectRolesOf(int $projectId, int $actorId): array
    {
        return $this->rolesWhere($projectId, null, $actorId);
    }

    /** @return array<int, string> the system names of the roles an actor holds on one form */
    public function formRolesOf(int $projectId, string $xmlFormId, int $actorId): array
    {
        return $this->rolesWhere($projectId, $xmlFormId, $actorId);
    }

    /** @return array<int, array{string, string, callable}> */
    private function projectRoutes(): array
    {
        return [
            ['GET', '#^/projects$#', fn () => $this->json(array_map(fn (array $project) => [...$project, 'verbs' => self::AccountVerbs], array_values($this->projects)))],
            ['POST', '#^/projects$#', fn (Request $request) => $this->createProject($request)],
            ['GET', '#^/projects/(\d+)$#', fn ($request, $query, $project) => $this->withProject($project, fn (array $found) => $this->json($found))],
            ['PATCH', '#^/projects/(\d+)$#', fn (Request $request, $query, $project) => $this->withProject($project, fn () => $this->updateProject((int) $project, $request))],
            ['DELETE', '#^/projects/(\d+)$#', fn ($request, $query, $project) => $this->withProject($project, fn () => $this->deleteProject((int) $project))],

            ['GET', '#^/projects/(\d+)/app-users$#', fn ($request, $query, $project) => $this->withProject($project, fn () => $this->listAppUsers((int) $project))],
            ['POST', '#^/projects/(\d+)/app-users$#', fn (Request $request, $query, $project) => $this->withProject($project, fn () => $this->createAppUser((int) $project, $request))],
            ['DELETE', '#^/projects/(\d+)/app-users/(\d+)$#', fn ($request, $query, $project, $actor) => $this->withProject($project, fn () => $this->revokeAppUser((int) $project, (int) $actor))],

            ['GET', '#^/projects/(\d+)/assignments$#', fn ($request, $query, $project) => $this->withProject($project, fn () => $this->listAssignments((int) $project, null))],
            ['GET', '#^/projects/(\d+)/assignments/forms$#', fn ($request, $query, $project) => $this->withProject($project, fn () => $this->listFormAssignments((int) $project))],
            ['POST', '#^/projects/(\d+)/assignments/([^/]+)/(\d+)$#', fn ($request, $query, $project, $role, $actor) => $this->withProject($project, fn () => $this->assign((int) $project, null, $role, (int) $actor))],
            ['DELETE', '#^/projects/(\d+)/assignments/([^/]+)/(\d+)$#', fn ($request, $query, $project, $role, $actor) => $this->withProject($project, fn () => $this->unassign((int) $project, null, $role, (int) $actor))],

            ['GET', '#^/projects/(\d+)/forms/([^/]+)/assignments/([^/]+)$#', fn ($request, $query, $project, $form, $role) => $this->withForm($project, $form, fn () => $this->listActorsWithRole((int) $project, $form, $role))],
            ['GET', '#^/projects/(\d+)/forms/([^/]+)/assignments$#', fn ($request, $query, $project, $form) => $this->withForm($project, $form, fn () => $this->listAssignments((int) $project, $form))],
            ['POST', '#^/projects/(\d+)/forms/([^/]+)/assignments/([^/]+)/(\d+)$#', fn ($request, $query, $project, $form, $role, $actor) => $this->withForm($project, $form, fn () => $this->assign((int) $project, $form, $role, (int) $actor))],
            ['DELETE', '#^/projects/(\d+)/forms/([^/]+)/assignments/([^/]+)/(\d+)$#', fn ($request, $query, $project, $form, $role, $actor) => $this->withForm($project, $form, fn () => $this->unassign((int) $project, $form, $role, (int) $actor))],
        ];
    }

    /** @param  callable(array<string, mixed>): PromiseInterface  $then */
    private function withProject(int | string $projectId, callable $then): PromiseInterface
    {
        $project = $this->projects[(int) $projectId] ?? null;

        return $project === null ? $this->notFound() : $then($project);
    }

    private function createProject(Request $request): PromiseInterface
    {
        $id = ++$this->lastProjectId;

        $this->hasProject($id, (string) $request['name']);
        $this->projects[$id]['description'] = $request['description'] ?? null;

        return $this->json([...$this->projects[$id], 'acteeId' => $this->acteeId("project-{$id}")]);
    }

    private function updateProject(int $projectId, Request $request): PromiseInterface
    {
        foreach (['name', 'description', 'archived'] as $attribute) {
            if (array_key_exists($attribute, $request->data())) {
                $this->projects[$projectId][$attribute] = $request[$attribute];
            }
        }

        $this->projects[$projectId]['updatedAt'] = $this->tick();

        return $this->json($this->projects[$projectId]);
    }

    private function deleteProject(int $projectId): PromiseInterface
    {
        unset($this->projects[$projectId]);

        return $this->success();
    }

    private function listAppUsers(int $projectId): PromiseInterface
    {
        return $this->json(array_values(array_filter(
            $this->appUsers,
            fn (array $appUser) => $appUser['projectId'] === $projectId && $appUser['deletedAt'] === null,
        )));
    }

    private function createAppUser(int $projectId, Request $request): PromiseInterface
    {
        $id = $this->nextActorId();

        $this->appUsers[$id] = [
            'projectId' => $projectId,
            'id' => $id,
            'type' => 'field_key',
            'displayName' => (string) $request['displayName'],
            'createdAt' => $this->tick(),
            'updatedAt' => null,
            'deletedAt' => null,
            'token' => hash('sha256', "synthetic-app-user-{$id}"),
        ];

        // The answer to the creation describes the session too. The list does not.
        return $this->json([...$this->appUsers[$id], 'csrf' => hash('sha256', "synthetic-app-user-csrf-{$id}"), 'expiresAt' => '9999-12-31T23:59:59.000Z']);
    }

    private function revokeAppUser(int $projectId, int $actorId): PromiseInterface
    {
        $appUser = $this->appUsers[$actorId] ?? null;

        if ($appUser === null || $appUser['projectId'] !== $projectId || $appUser['deletedAt'] !== null) {
            return $this->notFound();
        }

        $this->appUsers[$actorId]['deletedAt'] = $this->tick();

        return $this->success();
    }

    private function listAssignments(int $projectId, ?string $xmlFormId): PromiseInterface
    {
        $rows = collect($this->assignments)
            ->where('projectId', $projectId)
            ->where('xmlFormId', $xmlFormId)
            ->map(fn (array $assignment) => ['actorId' => $assignment['actorId'], 'roleId' => $assignment['roleId']])
            ->values()
            ->all();

        return $this->json($rows);
    }

    private function listFormAssignments(int $projectId): PromiseInterface
    {
        $rows = collect($this->assignments)
            ->where('projectId', $projectId)
            ->whereNotNull('xmlFormId')
            ->map(fn (array $assignment) => ['actorId' => $assignment['actorId'], 'xmlFormId' => $assignment['xmlFormId'], 'roleId' => $assignment['roleId']])
            ->values()
            ->all();

        return $this->json($rows);
    }

    /** The actors that hold the role on the form, as Central describes an actor: without its token. */
    private function listActorsWithRole(int $projectId, string $xmlFormId, string $role): PromiseInterface
    {
        $roleId = $this->roleIds[$role] ?? (in_array((int) $role, $this->roleIds, true) ? (int) $role : null);

        if ($roleId === null) {
            return $this->notFound();
        }

        $actors = collect($this->assignments)
            ->where('projectId', $projectId)
            ->where('xmlFormId', $xmlFormId)
            ->where('roleId', $roleId)
            ->map(fn (array $assignment) => collect($this->appUsers[$assignment['actorId']])->except(['projectId', 'token'])->all())
            ->values()
            ->all();

        return $this->json($actors);
    }

    private function assign(int $projectId, ?string $xmlFormId, string $role, int $actorId): PromiseInterface
    {
        $assignment = $this->assignmentFor($projectId, $xmlFormId, $role, $actorId);

        if ($assignment === null) {
            return $this->notFound();
        }

        if (in_array($assignment, $this->assignments, true)) {
            return $this->alreadyExists(
                ['actorId' => (string) $actorId, 'roleId' => (string) $assignment['roleId'], 'acteeId' => $this->acteeId("{$projectId}/{$xmlFormId}")],
                'assignments',
            );
        }

        $this->assignments[] = $assignment;

        return $this->success();
    }

    private function unassign(int $projectId, ?string $xmlFormId, string $role, int $actorId): PromiseInterface
    {
        $assignment = $this->assignmentFor($projectId, $xmlFormId, $role, $actorId);
        $position = $assignment === null ? false : array_search($assignment, $this->assignments, true);

        if ($position === false) {
            return $this->notFound();
        }

        unset($this->assignments[$position]);
        $this->assignments = array_values($this->assignments);

        return $this->success();
    }

    /**
     * Null when the role or the actor is unknown. The role is a system name or this install's id.
     *
     * @return ?array{projectId: int, xmlFormId: ?string, roleId: int, actorId: int}
     */
    private function assignmentFor(int $projectId, ?string $xmlFormId, string $role, int $actorId): ?array
    {
        $roleId = $this->roleIds[$role] ?? (in_array((int) $role, $this->roleIds, true) ? (int) $role : null);

        if ($roleId === null || ! isset($this->appUsers[$actorId])) {
            return null;
        }

        return ['projectId' => $projectId, 'xmlFormId' => $xmlFormId, 'roleId' => $roleId, 'actorId' => $actorId];
    }

    /** @return array<int, string> */
    private function rolesWhere(int $projectId, ?string $xmlFormId, int $actorId): array
    {
        return collect($this->assignments)
            ->where('projectId', $projectId)
            ->where('xmlFormId', $xmlFormId)
            ->where('actorId', $actorId)
            ->map(fn (array $assignment) => array_search($assignment['roleId'], $this->roleIds, true))
            ->values()
            ->all();
    }

    /**
     * An app user reaches Central through `/v1/key/<token>/…`. Only reading one assigned, open,
     * published form is faked here; OpenRosa form lists and submission upload are not.
     */
    private function respondToAppUser(string $token, string $method, string $route): PromiseInterface
    {
        $appUser = collect($this->appUsers)->firstWhere('token', $token);

        if ($appUser === null || $appUser['deletedAt'] !== null) {
            return $this->forbidden();
        }

        if ($method !== 'GET' || preg_match('#^/projects/(\d+)/forms/([^/]+)$#', $route, $found) !== 1) {
            return $this->forbidden();
        }

        [$projectId, $xmlFormId] = [(int) $found[1], $found[2]];
        $form = $this->forms["{$projectId}/{$xmlFormId}"] ?? null;
        $mayRead = in_array('app-user', $this->formRolesOf($projectId, $xmlFormId, $appUser['id']), true)
            || in_array('app-user', $this->projectRolesOf($projectId, $appUser['id']), true)
            || in_array('manager', $this->projectRolesOf($projectId, $appUser['id']), true);

        if ($form === null) {
            return $this->notFound();
        }

        if ($form['versions'] === [] || $form['state'] !== 'open' || ! $mayRead) {
            return $this->forbidden();
        }

        return $this->json($this->formBody($form));
    }
}
