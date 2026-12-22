<?php

namespace Stats4sd\OdkLink\Core\Central;

use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;

/** The form routes of ODK Central. Every form URL is built here. */
class FormsEndpoint
{
    private const string Xlsx = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function __construct(private CentralClient $client) {}

    /**
     * Null when the project has no such form.
     *
     * @throws CentralRequestFailed
     */
    public function find(int $project, string $xmlFormId): ?RemoteForm
    {
        return $this->read($this->path($project, $xmlFormId));
    }

    /**
     * The form's draft, with its `draftToken`. Null when the form has none.
     *
     * @throws CentralRequestFailed
     */
    public function draft(int $project, string $xmlFormId): ?RemoteForm
    {
        return $this->read($this->path($project, $xmlFormId) . '/draft');
    }

    /**
     * Uploads a workbook as a new form that has only a draft. The form id is the one in the workbook's
     * settings sheet. It is never published here.
     *
     * @throws CentralRequestFailed 400.15 when the workbook does not convert, 400.16 when it converts with warnings that were not waived, 409.3 when the form exists
     */
    public function create(int $project, string $path, bool $ignoreWarnings = false): RemoteForm
    {
        return RemoteForm::fromResponse($this->client->upload(
            "/projects/{$project}/forms",
            $path,
            self::Xlsx,
            ['publish' => 'false', 'ignoreWarnings' => $ignoreWarnings ? 'true' : 'false'],
        ));
    }

    /**
     * Uploads a workbook as the form's draft, in place of the one it has. ODK Central answers only that it
     * did, so read `draft()` for the new draft.
     *
     * @throws CentralRequestFailed 400.15 and 400.16 as for `create()`
     */
    public function replaceDraft(int $project, string $xmlFormId, string $path, bool $ignoreWarnings = false): void
    {
        $this->client->upload(
            $this->path($project, $xmlFormId) . '/draft',
            $path,
            self::Xlsx,
            ['ignoreWarnings' => $ignoreWarnings ? 'true' : 'false'],
        );
    }

    /**
     * A form ODK Central no longer has is deleted.
     *
     * @throws CentralRequestFailed
     */
    public function delete(int $project, string $xmlFormId): void
    {
        try {
            $this->client->delete($this->path($project, $xmlFormId));
        } catch (CentralRequestFailed $failed) {
            if (! $failed->isNotFound()) {
                throw $failed;
            }
        }
    }

    /**
     * Makes a draft from the published version: ODK Central copies its definition and its attachments into
     * a new draft, with a new draft token. Sent with no body.
     *
     * @throws CentralRequestFailed
     */
    public function restoreDraft(int $project, string $xmlFormId): void
    {
        $this->client->post($this->path($project, $xmlFormId) . '/draft');
    }

    /**
     * Publishes the draft under the version named. Always the explicit version: ODK Central refuses a
     * version it has published before with 409.6.
     *
     * @throws CentralRequestFailed
     */
    public function publish(int $project, string $xmlFormId, string $version): void
    {
        $this->client->post($this->path($project, $xmlFormId) . '/draft/publish', query: ['version' => $version]);
    }

    /**
     * The fields ODK Central read from the draft: the schema a build keeps.
     *
     * @return list<array<string, mixed>>
     *
     * @throws CentralRequestFailed
     */
    public function draftFields(int $project, string $xmlFormId): array
    {
        $fields = $this->client->get($this->path($project, $xmlFormId) . '/draft/fields', ['odata' => 'false']);

        return array_values(array_filter($fields, is_array(...)));
    }

    /**
     * The files the draft expects, each with whether ODK Central has it.
     *
     * @return list<RemoteAttachment>
     *
     * @throws CentralRequestFailed
     */
    public function draftAttachments(int $project, string $xmlFormId): array
    {
        $attachments = $this->client->get($this->path($project, $xmlFormId) . '/draft/attachments');

        return array_values(array_map(
            fn (mixed $attachment): RemoteAttachment => RemoteAttachment::fromResponse(is_array($attachment) ? $attachment : []),
            $attachments,
        ));
    }

    /**
     * Sends the bytes of one file the draft expects. ODK Central answers with the attachment; read
     * `draftAttachments()` for what it holds.
     *
     * @throws CentralRequestFailed
     */
    public function uploadDraftAttachment(int $project, string $xmlFormId, string $name, string $path, string $contentType): void
    {
        $this->client->upload($this->path($project, $xmlFormId) . '/draft/attachments/' . rawurlencode($name), $path, $contentType);
    }

    /**
     * How many submissions ODK Central holds for the form. Null when it has no such published form.
     *
     * @throws CentralRequestFailed
     */
    public function submissionCount(int $project, string $xmlFormId): ?int
    {
        try {
            $feed = $this->client->get($this->path($project, $xmlFormId) . '.svc/Submissions', ['$top' => 0, '$count' => 'true']);
        } catch (CentralRequestFailed $failed) {
            return $failed->isNotFound() ? null : throw $failed;
        }

        if (! is_int($feed['@odata.count'] ?? null)) {
            throw CentralRequestFailed::missingKey('submissions', '@odata.count');
        }

        return $feed['@odata.count'];
    }

    private function read(string $path): ?RemoteForm
    {
        try {
            return RemoteForm::fromResponse($this->client->get($path));
        } catch (CentralRequestFailed $failed) {
            return $failed->isNotFound() ? null : throw $failed;
        }
    }

    private function path(int $project, string $xmlFormId): string
    {
        return "/projects/{$project}/forms/" . rawurlencode($xmlFormId);
    }
}
