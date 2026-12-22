<?php

namespace Stats4sd\OdkLink\Core\Central;

use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;

/**
 * A form, or its draft, as ODK Central describes it. A form that has only a draft describes itself as that
 * draft, with the draft's version and token: only `publishedAt` says whether a version is live.
 */
final readonly class RemoteForm
{
    public function __construct(
        public string $xmlFormId,
        public ?string $version,
        public ?string $state,
        public ?string $draftToken,
        public ?string $publishedAt,
    ) {}

    /** The version ODK Central serves to devices. Null for a draft, and for a form that has only a draft. */
    public function publishedVersion(): ?string
    {
        return $this->publishedAt === null ? null : $this->version;
    }

    /**
     * @param  array<mixed>  $body
     *
     * @throws CentralRequestFailed `central_unexpected_response` when the form id is missing
     */
    public static function fromResponse(array $body): self
    {
        if (! is_string($body['xmlFormId'] ?? null)) {
            throw CentralRequestFailed::missingKey('form', 'xmlFormId');
        }

        $text = fn (string $key): ?string => is_string($body[$key] ?? null) ? $body[$key] : null;

        return new self($body['xmlFormId'], $text('version'), $text('state'), $text('draftToken'), $text('publishedAt'));
    }
}
