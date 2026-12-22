<?php

namespace Stats4sd\OdkLink\Core\Tests\Support\Central;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;

/**
 * Forms, drafts, form attachments, publishing and versions.
 *
 * Recorded in the round-two review: a draft may reuse the published version string and publishing it is
 * 409.6 unless `?version=` names a new one; an entity list is linked automatically only at the form's
 * first draft and later drafts inherit the state; new forms have `webformsEnabled: true`.
 *
 * Recorded by the real-Central suite of the reference app (C5 and C6, ODK Central v2026.3.1): the body of
 * a form, of a draft, of a version, of a field and of a form attachment; a form that has only a draft
 * describes itself as that draft; a draft that replaces another keeps its files by name and its draft
 * token, and a draft made from the published version (`POST …/draft` with no body) has that version's
 * files and a new token; an attachment's `hash` is the MD5 of its bytes, and an attachment without a file
 * has neither `updatedAt` nor `size`; an upload of an attachment is answered with the attachment; in the
 * list of versions only the live one has an `enketoId`; 400.15 has `details.error` and a null
 * `details.warnings`.
 *
 * Documented, not recorded: the body of an attachment linked to an entity list, and the message of 409.6.
 */
trait AnswersForms
{
    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** @var array<string, array<string, mixed>> keyed by "<projectId>/<xmlFormId>" */
    private array $forms = [];

    /** @var array<string, array{warnings: array<mixed>, times: int}> keyed by xmlFormId */
    private array $uploadWarnings = [];

    /** @var array<string, string> xmlFormId => the message of the 400.15 */
    private array $uploadRejections = [];

    /**
     * Answer the next upload(s) of a workbook for this form with 400.16 and these warnings, unless the
     * upload waives them with `ignoreWarnings=true`, which is accepted. Nothing is stored for a warned upload.
     *
     * @param  array<mixed>  $warnings  the `details.warnings` of the problem: a list, or `xlsFormWarnings` and `workflowWarnings`
     */
    public function warnOnUpload(string $xmlFormId, array $warnings, int $times = 1): static
    {
        $this->uploadWarnings[$xmlFormId] = ['warnings' => $warnings, 'times' => $times];

        return $this;
    }

    /** Answer every upload of a workbook for this form with 400.15, whether or not warnings are waived. */
    public function rejectUpload(string $xmlFormId, string $message): static
    {
        $this->uploadRejections[$xmlFormId] = $message;

        return $this;
    }

    /**
     * The form's draft as Central holds it, or null when it has none: its version, the uploaded workbook,
     * the draft token and each expected attachment with the MD5 of its file (null while it has none).
     *
     * @return ?array{version: string, workbook: ?string, draftToken: string, attachments: array<string, ?string>}
     */
    public function draftOf(int $projectId, string $xmlFormId): ?array
    {
        $draft = $this->forms["{$projectId}/{$xmlFormId}"]['draft'] ?? null;

        if ($draft === null) {
            return null;
        }

        return [
            'version' => $draft['version'],
            'workbook' => $draft['workbook'],
            'draftToken' => $draft['draftToken'],
            'attachments' => array_map(fn (array $attachment): ?string => $attachment['bytes'] === null ? null : md5($attachment['bytes']), $draft['attachments']),
        ];
    }

    /** @return list<string> The versions Central has published for the form, oldest first. Empty for a form it does not have. */
    public function versionsOf(int $projectId, string $xmlFormId): array
    {
        return array_values(array_column($this->forms["{$projectId}/{$xmlFormId}"]['versions'] ?? [], 'version'));
    }

    /** @return list<int> The actors assigned to the form as app users, in order. */
    public function assignedAppUsers(int $projectId, string $xmlFormId): array
    {
        $actors = [];

        foreach ($this->assignments as $assignment) {
            if ($assignment['projectId'] === $projectId && $assignment['xmlFormId'] === $xmlFormId && $assignment['roleId'] === $this->roleIds['app-user']) {
                $actors[] = (int) $assignment['actorId'];
            }
        }

        sort($actors);

        return $actors;
    }

    /** @param  array<string, mixed>  $query */
    private function conversionProblem(string $xmlFormId, array $query): ?PromiseInterface
    {
        if (isset($this->uploadRejections[$xmlFormId])) {
            return $this->problem(400.15, 'The given XLSForm file was not valid. Please see the error details for more information.', [
                'error' => $this->uploadRejections[$xmlFormId],
                'warnings' => null,
            ]);
        }

        if (! isset($this->uploadWarnings[$xmlFormId]) || ($query['ignoreWarnings'] ?? 'false') === 'true') {
            return null;
        }

        $warnings = $this->uploadWarnings[$xmlFormId]['warnings'];

        if (--$this->uploadWarnings[$xmlFormId]['times'] <= 0) {
            unset($this->uploadWarnings[$xmlFormId]);
        }

        return $this->problem(
            400.16,
            'The Form is valid, but with warnings. Please check the warnings and if they are acceptable resubmit with ?ignoreWarnings=true',
            ['warnings' => $warnings],
        );
    }

    /**
     * A form that is already live, without going through an upload.
     *
     * @param  array<int, array{path: string, name: string, type: string, binary: ?bool, selectMultiple: ?bool}>  $fields
     */
    public function hasPublishedForm(int $projectId, string $xmlFormId, string $version = '1', array $fields = []): static
    {
        $createdAt = $this->tick();

        $this->forms["{$projectId}/{$xmlFormId}"] = [
            'projectId' => $projectId,
            'xmlFormId' => $xmlFormId,
            'state' => 'open',
            'createdAt' => $createdAt,
            'updatedAt' => null,
            'webformsEnabled' => true,
            'draft' => null,
            'versions' => [[
                'name' => $xmlFormId,
                'version' => $version,
                'workbook' => null,
                'digest' => hash('sha256', "{$projectId}/{$xmlFormId}/{$version}"),
                'fields' => $fields,
                'attachments' => [],
                'publishedAt' => $createdAt,
                'draftToken' => null,
            ]],
        ];

        return $this;
    }

    /** @return array<int, array{string, string, callable}> */
    private function formRoutes(): array
    {
        $form = '/projects/(\d+)/forms/([^/]+)';

        return [
            ['GET', '#^/projects/(\d+)/forms$#', fn ($request, $query, $project) => $this->withProject($project, fn () => $this->listForms((int) $project))],
            ['POST', '#^/projects/(\d+)/forms$#', fn (Request $request, array $query, $project) => $this->withProject($project, fn () => $this->createForm((int) $project, $request, $query))],

            ['GET', "#^{$form}/draft\.xlsx$#", fn ($request, $query, $project, $id) => $this->withDraft($project, $id, fn (array $found) => $this->workbook($found['draft']))],
            ['GET', "#^{$form}\.xlsx$#", fn ($request, $query, $project, $id) => $this->withPublished($project, $id, fn (array $found) => $this->workbook(end($found['versions'])))],

            ['GET', "#^{$form}$#", fn ($request, $query, $project, $id) => $this->withForm($project, $id, fn (array $found) => $this->json($this->formBody($found)))],
            ['PATCH', "#^{$form}$#", fn (Request $request, $query, $project, $id) => $this->withForm($project, $id, fn () => $this->updateForm("{$project}/{$id}", $request))],
            ['DELETE', "#^{$form}$#", fn ($request, $query, $project, $id) => $this->withForm($project, $id, fn () => $this->deleteForm((int) $project, $id))],
            ['GET', "#^{$form}/fields$#", fn ($request, $query, $project, $id) => $this->withPublished($project, $id, fn (array $found) => $this->json(end($found['versions'])['fields']))],
            ['GET', "#^{$form}/attachments$#", fn ($request, $query, $project, $id) => $this->withPublished($project, $id, fn (array $found) => $this->json($this->attachmentBodies(end($found['versions']))))],
            ['GET', "#^{$form}/versions$#", fn ($request, $query, $project, $id) => $this->withForm($project, $id, fn (array $found) => $this->listVersions($found))],

            ['GET', "#^{$form}/draft$#", fn ($request, $query, $project, $id) => $this->withDraft($project, $id, fn (array $found) => $this->json($this->formBody($found, $found['draft'])))],
            ['POST', "#^{$form}/draft$#", fn (Request $request, array $query, $project, $id) => $this->withForm($project, $id, fn () => $this->replaceDraft("{$project}/{$id}", $request, $query))],
            ['DELETE', "#^{$form}/draft$#", fn ($request, $query, $project, $id) => $this->withDraft($project, $id, fn () => $this->deleteDraft("{$project}/{$id}"))],
            ['POST', "#^{$form}/draft/publish$#", fn ($request, array $query, $project, $id) => $this->withDraft($project, $id, fn () => $this->publish("{$project}/{$id}", $query['version'] ?? null))],
            ['GET', "#^{$form}/draft/fields$#", fn ($request, $query, $project, $id) => $this->withDraft($project, $id, fn (array $found) => $this->json($found['draft']['fields']))],

            ['GET', "#^{$form}/draft/attachments$#", fn ($request, $query, $project, $id) => $this->withDraft($project, $id, fn (array $found) => $this->json($this->attachmentBodies($found['draft'])))],
            ['GET', "#^{$form}/draft/attachments/([^/]+)$#", fn ($request, $query, $project, $id, $name) => $this->withDraftAttachment($project, $id, $name, fn (array $attachment) => $this->downloadAttachment($attachment))],
            ['POST', "#^{$form}/draft/attachments/([^/]+)$#", fn (Request $request, $query, $project, $id, $name) => $this->withDraftAttachment($project, $id, $name, fn () => $this->uploadFormAttachment("{$project}/{$id}", $name, $request->body()))],
            ['PATCH', "#^{$form}/draft/attachments/([^/]+)$#", fn (Request $request, $query, $project, $id, $name) => $this->withDraftAttachment($project, $id, $name, fn () => $this->linkFormAttachment((int) $project, $id, $name, (bool) ($request->data()['dataset'] ?? false)))],
            ['DELETE', "#^{$form}/draft/attachments/([^/]+)$#", fn ($request, $query, $project, $id, $name) => $this->withDraftAttachment($project, $id, $name, fn () => $this->clearFormAttachment("{$project}/{$id}", $name))],
        ];
    }

    /** @param  callable(array<string, mixed>): PromiseInterface  $then */
    private function withForm(int | string $projectId, string $xmlFormId, callable $then): PromiseInterface
    {
        $form = $this->forms["{$projectId}/{$xmlFormId}"] ?? null;

        return $form === null || ! isset($this->projects[(int) $projectId]) ? $this->notFound() : $then($form);
    }

    /** @param  callable(array<string, mixed>): PromiseInterface  $then */
    private function withDraft(int | string $projectId, string $xmlFormId, callable $then): PromiseInterface
    {
        return $this->withForm($projectId, $xmlFormId, fn (array $form) => $form['draft'] === null ? $this->notFound() : $then($form));
    }

    /** @param  callable(array<string, mixed>): PromiseInterface  $then */
    private function withPublished(int | string $projectId, string $xmlFormId, callable $then): PromiseInterface
    {
        return $this->withForm($projectId, $xmlFormId, fn (array $form) => $form['versions'] === [] ? $this->notFound() : $then($form));
    }

    /** @param  callable(array<string, mixed>): PromiseInterface  $then */
    private function withDraftAttachment(int | string $projectId, string $xmlFormId, string $name, callable $then): PromiseInterface
    {
        return $this->withDraft($projectId, $xmlFormId, function (array $form) use ($name, $then) {
            $attachment = $form['draft']['attachments'][$name] ?? null;

            return $attachment === null ? $this->notFound() : $then($attachment);
        });
    }

    private function listForms(int $projectId): PromiseInterface
    {
        $forms = array_filter($this->forms, fn (array $form) => $form['projectId'] === $projectId);

        return $this->json(array_values(array_map(fn (array $form) => $this->formBody($form), $forms)));
    }

    /** @param  array<string, mixed>  $query */
    private function createForm(int $projectId, Request $request, array $query): PromiseInterface
    {
        $upload = UploadedXlsform::fromBytes($request->body());
        $xmlFormId = $upload->formId ?? ($request->header('X-XlsForm-FormId-Fallback')[0] ?? null);

        if ($xmlFormId === null) {
            throw new LogicException('FakeOdkCentral needs a form_id in the settings sheet or the X-XlsForm-FormId-Fallback header.');
        }

        $key = "{$projectId}/{$xmlFormId}";

        if (isset($this->forms[$key])) {
            return $this->alreadyExists(['projectId' => (string) $projectId, 'xmlFormId' => $xmlFormId], 'forms');
        }

        $problem = $this->conversionProblem($xmlFormId, $query);

        if ($problem !== null) {
            return $problem;
        }

        $this->forms[$key] = [
            'projectId' => $projectId,
            'xmlFormId' => $xmlFormId,
            'state' => 'open',
            'createdAt' => $this->tick(),
            'updatedAt' => null,
            'webformsEnabled' => true,
            'draft' => null,
            'versions' => [],
        ];

        $this->forms[$key]['draft'] = $this->definition($key, $upload, $request->body(), isFirstDraft: true);

        if (($query['publish'] ?? 'false') === 'true') {
            $this->publish($key, null);
        }

        $form = $this->forms[$key];

        return $this->json($this->formBody($form, $form['draft']));
    }

    /**
     * A workbook in the body (a zip, so it starts with PK) replaces the draft; without one the published version is copied.
     *
     * @param  array<string, mixed>  $query
     */
    private function replaceDraft(string $key, Request $request, array $query = []): PromiseInterface
    {
        $form = $this->forms[$key];

        if (! str_starts_with($request->body(), 'PK')) {
            if ($form['versions'] === []) {
                throw new LogicException('FakeOdkCentral cannot make a draft from nothing: the form has no published version to copy.');
            }

            $this->forms[$key]['draft'] = [...end($form['versions']), 'publishedAt' => null, 'draftToken' => $this->draftToken($key)];

            return $this->success();
        }

        $upload = UploadedXlsform::fromBytes($request->body());

        if ($upload->formId !== null && $upload->formId !== $form['xmlFormId']) {
            throw new LogicException("FakeOdkCentral: a draft for [{$form['xmlFormId']}] was uploaded with form_id [{$upload->formId}]. Central refuses this; its answer was not recorded.");
        }

        $problem = $this->conversionProblem($form['xmlFormId'], $query);

        if ($problem !== null) {
            return $problem;
        }

        $this->forms[$key]['draft'] = $this->definition($key, $upload, $request->body(), isFirstDraft: false);
        $this->forms[$key]['updatedAt'] = $this->timestamp();

        return $this->success();
    }

    /**
     * Attachments keep the file or link the previous definition had under the same name. An entity
     * list is linked without being asked only when this is the form's first draft. A draft that
     * replaces another keeps its draft token (recorded).
     *
     * @return array<string, mixed>
     */
    private function definition(string $key, UploadedXlsform $upload, string $bytes, bool $isFirstDraft): array
    {
        $form = $this->forms[$key];
        $previous = $form['draft'] ?? ($form['versions'] === [] ? null : end($form['versions']));
        $attachments = [];

        foreach ($upload->attachments as $name => $type) {
            $attachments[$name] = $previous['attachments'][$name] ?? [
                'type' => $type,
                'bytes' => null,
                'dataset' => $isFirstDraft && $this->entityListFor($form['projectId'], $name) !== null,
                'updatedAt' => null,
            ];
        }

        ksort($attachments);

        return [
            'name' => $upload->title ?? $form['xmlFormId'],
            'version' => $upload->version,
            'workbook' => $bytes,
            'digest' => hash('sha256', $bytes),
            'fields' => $upload->fields,
            'attachments' => $attachments,
            'publishedAt' => null,
            'draftToken' => $form['draft']['draftToken'] ?? $this->draftToken($key),
        ];
    }

    private function draftToken(string $key): string
    {
        return hash('sha256', "synthetic-draft-token/{$key}/{$this->tick()}");
    }

    private function deleteDraft(string $key): PromiseInterface
    {
        $this->forms[$key]['draft'] = null;

        return $this->success();
    }

    private function publish(string $key, ?string $version): PromiseInterface
    {
        $form = $this->forms[$key];
        $version ??= $form['draft']['version'];

        if (in_array($version, array_column($form['versions'], 'version'), true)) {
            return $this->problem(
                409.6,
                "You tried to publish the form '{$form['xmlFormId']}' with version '{$version}', but a published form has already existed in this project with those identifiers.",
                ['xmlFormId' => $form['xmlFormId'], 'version' => $version],
            );
        }

        $publishedAt = $this->tick();

        $this->forms[$key]['versions'][] = [...$form['draft'], 'version' => $version, 'publishedAt' => $publishedAt, 'draftToken' => null];
        $this->forms[$key]['draft'] = null;
        $this->forms[$key]['updatedAt'] = $publishedAt;

        return $this->success();
    }

    private function updateForm(string $key, Request $request): PromiseInterface
    {
        foreach (['state', 'webformsEnabled'] as $attribute) {
            if (array_key_exists($attribute, $request->data())) {
                $this->forms[$key][$attribute] = $request[$attribute];
            }
        }

        $this->forms[$key]['updatedAt'] = $this->tick();

        return $this->json($this->formBody($this->forms[$key]));
    }

    private function deleteForm(int $projectId, string $xmlFormId): PromiseInterface
    {
        unset($this->forms["{$projectId}/{$xmlFormId}"], $this->submissions["{$projectId}/{$xmlFormId}"]);

        $this->assignments = array_values(array_filter(
            $this->assignments,
            fn (array $assignment) => ! ($assignment['projectId'] === $projectId && $assignment['xmlFormId'] === $xmlFormId),
        ));

        return $this->success();
    }

    /** @param  array<string, mixed>  $form */
    private function listVersions(array $form): PromiseInterface
    {
        $versions = array_map(fn (array $definition) => $this->formBody($form, $definition), array_reverse($form['versions']));

        // Recorded: a version that is no longer the live one has no web form.
        foreach (array_keys($versions) as $position) {
            if ($position > 0) {
                $versions[$position] = [...$versions[$position], 'enketoId' => null, 'enketoOnceId' => null];
            }
        }

        return $this->json($versions);
    }

    /**
     * The form as Central describes it. Without a definition it is the live form: the latest
     * published version, or, while the form has only a draft, that draft with its version and its
     * `draftToken` (recorded on ODK Central v2026.3.1). A draft has no `enketoOnceId`.
     *
     * @param  array<string, mixed>  $form
     * @param  ?array<string, mixed>  $definition
     * @return array<string, mixed>
     */
    private function formBody(array $form, ?array $definition = null): array
    {
        $definition ??= $form['versions'] === [] ? $form['draft'] : end($form['versions']);
        $digest = $definition['digest'] ?? null;
        $isDraft = ($definition['publishedAt'] ?? null) === null;

        return [
            'projectId' => $form['projectId'],
            'xmlFormId' => $form['xmlFormId'],
            'state' => $form['state'],
            'enketoId' => $digest === null ? null : substr($digest, 0, 32),
            'enketoOnceId' => $digest === null || $isDraft ? null : substr($digest, 32, 32),
            'createdAt' => $form['createdAt'],
            'updatedAt' => $form['updatedAt'],
            'keyId' => null,
            'version' => $definition['version'] ?? null,
            'hash' => $digest === null ? null : md5($digest),
            'sha' => $digest === null ? null : sha1($digest),
            'sha256' => $digest,
            'draftToken' => $definition['draftToken'] ?? null,
            'publishedAt' => $definition['publishedAt'] ?? null,
            'name' => $definition['name'] ?? null,
            'webformsEnabled' => $form['webformsEnabled'],
        ];
    }

    /** @param  array<string, mixed>  $definition */
    private function workbook(array $definition): PromiseInterface
    {
        if ($definition['workbook'] === null) {
            throw new LogicException('FakeOdkCentral has no workbook for a form seeded with hasPublishedForm().');
        }

        return Http::response($definition['workbook'], 200, ['Content-Type' => self::XLSX]);
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return array<int, array<string, mixed>>
     */
    private function attachmentBodies(array $definition): array
    {
        $bodies = [];

        foreach ($definition['attachments'] as $name => $attachment) {
            $bodies[] = $this->attachmentBody($name, $attachment);
        }

        return $bodies;
    }

    /**
     * Recorded: `hash` is the MD5 of the file; `updatedAt` is absent until the attachment has been given
     * something, and `size` is there only with a file.
     *
     * @param  array{type: string, bytes: ?string, dataset: bool, updatedAt: ?string}  $attachment
     * @return array<string, mixed>
     */
    private function attachmentBody(string $name, array $attachment): array
    {
        return [
            'name' => $name,
            'type' => $attachment['type'],
            'hash' => $attachment['bytes'] === null ? null : md5($attachment['bytes']),
            'exists' => $attachment['bytes'] !== null || $attachment['dataset'],
            'blobExists' => $attachment['bytes'] !== null,
            'datasetExists' => $attachment['dataset'],
            ...($attachment['updatedAt'] === null ? [] : ['updatedAt' => $attachment['updatedAt']]),
            ...($attachment['bytes'] === null ? [] : ['size' => strlen($attachment['bytes'])]),
        ];
    }

    /** @param  array{type: string, bytes: ?string, dataset: bool, updatedAt: ?string}  $attachment */
    private function downloadAttachment(array $attachment): PromiseInterface
    {
        if ($attachment['dataset']) {
            throw new LogicException('FakeOdkCentral does not generate the CSV of a linked entity list.');
        }

        return $attachment['bytes'] === null ? $this->notFound() : Http::response($attachment['bytes'], 200);
    }

    private function uploadFormAttachment(string $key, string $name, string $bytes): PromiseInterface
    {
        $this->forms[$key]['draft']['attachments'][$name] = [
            ...$this->forms[$key]['draft']['attachments'][$name],
            'bytes' => $bytes,
            'dataset' => false,
            'updatedAt' => $this->tick(),
        ];

        return $this->json($this->attachmentBody($name, $this->forms[$key]['draft']['attachments'][$name]));
    }

    private function linkFormAttachment(int $projectId, string $xmlFormId, string $name, bool $link): PromiseInterface
    {
        if ($link && $this->entityListFor($projectId, $name) === null) {
            return $this->notFound();
        }

        $key = "{$projectId}/{$xmlFormId}";

        $this->forms[$key]['draft']['attachments'][$name] = [
            ...$this->forms[$key]['draft']['attachments'][$name],
            'bytes' => $link ? null : $this->forms[$key]['draft']['attachments'][$name]['bytes'],
            'dataset' => $link,
            'updatedAt' => $this->tick(),
        ];

        return $this->json($this->attachmentBody($name, $this->forms[$key]['draft']['attachments'][$name]));
    }

    private function clearFormAttachment(string $key, string $name): PromiseInterface
    {
        $this->forms[$key]['draft']['attachments'][$name] = [
            ...$this->forms[$key]['draft']['attachments'][$name],
            'bytes' => null,
            'dataset' => false,
            'updatedAt' => $this->tick(),
        ];

        return $this->success();
    }
}
