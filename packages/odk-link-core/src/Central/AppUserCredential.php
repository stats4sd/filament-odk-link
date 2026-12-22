<?php

namespace Stats4sd\OdkLink\Core\Central;

use SensitiveParameter;
use stdClass;

/**
 * What a device needs to collect data as one app user. It holds the token, so it is made only by
 * `Actions\ReadAppUserCredential` and has no array, JSON or string form of its own: a caller asks for the
 * one thing it shows. Drawing a QR image from `qrPayload()` is the user interface's work.
 */
final readonly class AppUserCredential
{
    public function __construct(
        private string $centralUrl,
        #[SensitiveParameter]
        private string $token,
        private int $centralProjectId,
        public string $projectName,
        public string $displayName,
    ) {}

    /** The address ODK Collect is given as its server: it carries the token. */
    public function serverUrl(): string
    {
        return "{$this->centralUrl}/v1/key/{$this->token}/projects/{$this->centralProjectId}";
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
            'project' => ['name' => $this->projectName],
            'admin' => new stdClass,
        ];
    }

    /** The settings as ODK Collect expects them in a QR code: JSON, zlib-compressed, then base64. */
    public function qrPayload(): string
    {
        return base64_encode((string) gzcompress((string) json_encode($this->collectSettings(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
    }
}
