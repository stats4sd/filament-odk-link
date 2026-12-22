<?php

namespace Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Stands in for ODK Central over `Http::fake`, for the routes an owner's project, its app users and the
 * deploy and publish of a form need: signing in, projects, app users, a form's draft with its files, its
 * publication and its assignments. This suite runs with `ODK_URL` unset, so `install()` also configures the
 * package for the faked server. Every value is synthetic, and a route it does not know fails the test.
 *
 * A form is read from the uploaded workbook only as far as a deploy needs: its `form_id`, its `version` and
 * the files its survey names. It converts nothing and warns about nothing.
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

    /**
     * Keyed by "<projectId>/<xmlFormId>". `attachments` is file name => bytes, null until uploaded;
     * `publishedAttachments` is the same for the version that is live.
     *
     * @var array<string, array{xmlFormId: string, versions: list<string>, draft: ?array{version: string, draftToken: string, attachments: array<string, ?string>}, assigned: list<int>, publishedAttachments?: array<string, ?string>}>
     */
    private array $forms = [];

    private int $drafts = 0;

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

    /**
     * The forms of one project, by xmlFormId: the versions published, oldest first, the draft and the actors
     * assigned as app users.
     *
     * @return array<string, array{xmlFormId: string, versions: list<string>, draft: ?array{version: string, draftToken: string, attachments: array<string, ?string>}, assigned: list<int>, publishedAttachments?: array<string, ?string>}>
     */
    public function forms(int $projectId): array
    {
        $forms = [];

        foreach ($this->forms as $key => $form) {
            if (str_starts_with($key, "{$projectId}/")) {
                $forms[$form['xmlFormId']] = $form;
            }
        }

        return $forms;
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
            $method === 'POST' && preg_match('#^/projects/(\d+)/forms$#', $path, $found) === 1 => $this->uploadDraft((int) $found[1], null, $request),
            preg_match('#^/projects/(\d+)/forms/([^/]+?)(\.svc/Submissions|/.+)?$#', $path, $found) === 1 => $this->respondForForm($method, (int) $found[1], rawurldecode($found[2]), $found[3] ?? '', $request),
            default => throw new LogicException("FakedCentral does not fake {$method} {$path}"),
        };
    }

    private function respondForForm(string $method, int $projectId, string $xmlFormId, string $rest, Request $request): PromiseInterface
    {
        $key = "{$projectId}/{$xmlFormId}";
        $form = $this->forms[$key] ?? null;

        if ($form === null) {
            return $this->notFound();
        }

        $draft = $form['draft'];
        $published = $form['versions'] === [] ? null : $form['versions'][array_key_last($form['versions'])];

        return match (true) {
            // Recorded on ODK Central: a form that has only a draft describes itself as that draft.
            $method === 'GET' && $rest === '' => Http::response($published === null && $draft !== null
                ? $this->formBody($form, $draft['version'], $draft['draftToken'])
                : $this->formBody($form, $published, null)),
            $method === 'DELETE' && $rest === '' => $this->deleteForm($key),
            // No submission is ever sent to this stand-in.
            $method === 'GET' && $rest === '.svc/Submissions' => Http::response(['value' => [], '@odata.count' => 0]),
            $method === 'POST' && $rest === '/draft' => $this->uploadDraft($projectId, $xmlFormId, $request),
            $method === 'GET' && $rest === '/draft' => $draft === null ? $this->notFound() : Http::response($this->formBody($form, $draft['version'], $draft['draftToken'])),
            $method === 'GET' && $rest === '/draft/fields' => $draft === null ? $this->notFound() : Http::response([['path' => '/meta', 'name' => 'meta', 'type' => 'structure', 'binary' => null, 'selectMultiple' => null]]),
            $method === 'GET' && $rest === '/draft/attachments' => $draft === null ? $this->notFound() : Http::response($this->attachmentBodies($draft['attachments'])),
            $method === 'POST' && preg_match('#^/draft/attachments/(.+)$#', $rest, $found) === 1 => $this->uploadAttachment($key, rawurldecode($found[1]), $request),
            $method === 'POST' && $rest === '/draft/publish' => $this->publish($key, $request),
            $method === 'GET' && $rest === '/assignments/app-user' => Http::response(array_map(fn (int $actorId) => ['id' => $actorId, 'type' => 'field_key', 'displayName' => $this->appUsers[$actorId]['displayName'] ?? 'Synthetic'], $form['assigned'])),
            $method === 'POST' && preg_match('#^/assignments/app-user/(\d+)$#', $rest, $found) === 1 => $this->assign($key, (int) $found[1], true),
            $method === 'DELETE' && preg_match('#^/assignments/app-user/(\d+)$#', $rest, $found) === 1 => $this->assign($key, (int) $found[1], false),
            default => throw new LogicException("FakedCentral does not fake {$method} /projects/{$projectId}/forms/{$xmlFormId}{$rest}"),
        };
    }

    /** A workbook in the body makes or replaces the draft; an empty body copies the published version, files included. */
    private function uploadDraft(int $projectId, ?string $xmlFormId, Request $request): PromiseInterface
    {
        $isWorkbook = str_starts_with($request->body(), 'PK');

        if ($xmlFormId !== null && ! $isWorkbook) {
            $key = "{$projectId}/{$xmlFormId}";
            $published = $this->forms[$key]['versions'];

            if ($published === []) {
                return Http::response(['message' => 'There is no published version to copy.', 'code' => 400.2], 400);
            }

            $this->forms[$key]['draft'] = [
                'version' => $published[array_key_last($published)],
                'draftToken' => $this->draftToken(),
                'attachments' => $this->forms[$key]['publishedAttachments'] ?? [],
            ];

            return Http::response(['success' => true]);
        }

        $uploaded = $this->readWorkbook($request->body());
        $key = "{$projectId}/{$uploaded['formId']}";

        if ($xmlFormId === null && isset($this->forms[$key])) {
            return Http::response(['message' => 'A resource already exists with projectId,xmlFormId value(s) of '.$projectId.','.$uploaded['formId'].'.', 'code' => 409.3], 409);
        }

        $kept = $this->forms[$key]['draft']['attachments'] ?? $this->forms[$key]['publishedAttachments'] ?? [];
        $attachments = [];

        foreach ($uploaded['attachments'] as $name) {
            $attachments[$name] = $kept[$name] ?? null;
        }

        $this->forms[$key] = [
            'xmlFormId' => $uploaded['formId'],
            'versions' => $this->forms[$key]['versions'] ?? [],
            'assigned' => $this->forms[$key]['assigned'] ?? [],
            ...(isset($this->forms[$key]['publishedAttachments']) ? ['publishedAttachments' => $this->forms[$key]['publishedAttachments']] : []),
            'draft' => ['version' => $uploaded['version'], 'draftToken' => $this->draftToken(), 'attachments' => $attachments],
        ];

        return Http::response($xmlFormId === null ? $this->formBody($this->forms[$key], $uploaded['version'], $this->forms[$key]['draft']['draftToken']) : ['success' => true]);
    }

    private function uploadAttachment(string $key, string $name, Request $request): PromiseInterface
    {
        if (! array_key_exists($name, $this->forms[$key]['draft']['attachments'] ?? [])) {
            return $this->notFound();
        }

        $this->forms[$key]['draft']['attachments'][$name] = $request->body();

        return Http::response(['success' => true]);
    }

    private function publish(string $key, Request $request): PromiseInterface
    {
        $draft = $this->forms[$key]['draft'];

        if ($draft === null) {
            return $this->notFound();
        }

        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $version = (string) ($query['version'] ?? $draft['version']);

        if (in_array($version, $this->forms[$key]['versions'], true)) {
            return Http::response(['message' => 'A resource already exists with version value(s) of '.$version.'.', 'code' => 409.6], 409);
        }

        $this->forms[$key]['versions'][] = $version;
        $this->forms[$key]['publishedAttachments'] = $draft['attachments'];
        $this->forms[$key]['draft'] = null;

        return Http::response(['success' => true]);
    }

    private function assign(string $key, int $actorId, bool $assigned): PromiseInterface
    {
        $actors = array_values(array_diff($this->forms[$key]['assigned'], [$actorId]));

        if (! $assigned && count($actors) === count($this->forms[$key]['assigned'])) {
            return $this->notFound();
        }

        $this->forms[$key]['assigned'] = $assigned ? [...$actors, $actorId] : $actors;

        return Http::response(['success' => true]);
    }

    private function deleteForm(string $key): PromiseInterface
    {
        unset($this->forms[$key]);

        return Http::response(['success' => true]);
    }

    /**
     * @param  array<string, mixed>  $form
     * @return array<string, mixed>
     */
    private function formBody(array $form, ?string $version, ?string $draftToken): array
    {
        return [
            'xmlFormId' => $form['xmlFormId'],
            'name' => $form['xmlFormId'],
            'version' => $version,
            'state' => 'open',
            'draftToken' => $draftToken,
            'publishedAt' => $draftToken === null && $form['versions'] !== [] ? now()->toIso8601ZuluString('millisecond') : null,
        ];
    }

    /**
     * @param  array<string, ?string>  $attachments
     * @return list<array<string, mixed>>
     */
    private function attachmentBodies(array $attachments): array
    {
        $bodies = [];

        foreach ($attachments as $name => $bytes) {
            $bodies[] = [
                'name' => $name,
                'type' => 'file',
                'exists' => $bytes !== null,
                'blobExists' => $bytes !== null,
                'datasetExists' => false,
                'hash' => $bytes === null ? null : md5($bytes),
            ];
        }

        return $bodies;
    }

    private function draftToken(): string
    {
        return hash('sha256', 'synthetic-draft-'.(++$this->drafts));
    }

    /**
     * The form id, the version and the files a workbook's survey names.
     *
     * @return array{formId: string, version: string, attachments: list<string>}
     */
    private function readWorkbook(string $bytes): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'faked-central-');
        file_put_contents($path, $bytes);

        try {
            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(true);
            $workbook = $reader->load($path);
            $settings = $workbook->getSheetByName('settings')?->toArray(null, false, false) ?? [];
            $survey = $workbook->getSheetByName('survey')?->toArray(null, false, false) ?? [];
            $workbook->disconnectWorksheets();
        } finally {
            unlink($path);
        }

        $setting = array_combine(array_map(strval(...), $settings[0] ?? []), $settings[1] ?? []);
        $headers = array_map(strval(...), $survey[0] ?? []);
        $attachments = [];

        foreach (array_slice($survey, 1) as $row) {
            foreach ($headers as $column => $header) {
                $value = trim((string) ($row[$column] ?? ''));

                if ($header === 'type' && preg_match('/^select_(?:one|multiple)_from_file\s+(\S+)/', $value, $found) === 1) {
                    $attachments[] = $found[1];
                }

                if ($value !== '' && preg_match('/^(?:media::)?(big-image|image|audio|video)(?:::.*)?$/i', $header) === 1) {
                    $attachments[] = $value;
                }
            }
        }

        return [
            'formId' => (string) ($setting['form_id'] ?? ''),
            'version' => (string) ($setting['version'] ?? ''),
            'attachments' => array_values(array_unique($attachments)),
        ];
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
