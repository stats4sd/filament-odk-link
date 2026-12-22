<?php

namespace Stats4sd\OdkLink\Core\Central;

use SensitiveParameter;
use stdClass;

/**
 * What a device needs to try a form's draft. It holds the draft token, so it is made only by
 * `Actions\ReadDraftCredential` and has no array, JSON or string form of its own: a caller asks for the one
 * thing it shows. Drawing a QR image from `qrPayload()` is the user interface's work.
 */
final readonly class DraftCredential
{
    public function __construct(
        private string $centralUrl,
        #[SensitiveParameter]
        private string $draftToken,
        private int $centralProjectId,
        private string $xmlFormId,
        public string $formTitle,
    ) {}

    /** The address ODK Collect is given as its server for the draft: it carries the draft token. */
    public function serverUrl(): string
    {
        return "{$this->centralUrl}/v1/test/{$this->draftToken}/projects/{$this->centralProjectId}/forms/" . rawurlencode($this->xmlFormId) . '/draft';
    }

    /**
     * The settings document ODK Collect reads from a QR code.
     *
     * @return array{general: array{server_url: string}, project: array{name: string}, admin: stdClass}
     */
    public function collectSettings(): array
    {
        return [
            'general' => ['server_url' => $this->serverUrl()],
            'project' => ['name' => $this->formTitle],
            'admin' => new stdClass,
        ];
    }

    /** The settings as ODK Collect expects them in a QR code: JSON, zlib-compressed, then base64. */
    public function qrPayload(): string
    {
        return base64_encode((string) gzcompress((string) json_encode($this->collectSettings(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
    }
}
