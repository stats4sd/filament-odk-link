<?php

namespace Stats4sd\OdkLink\Core\Central;

use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;

/** A form, or its draft, as ODK Central describes it. A form that has only a draft has no version of its own. */
final readonly class RemoteForm
{
    public function __construct(
        public string $xmlFormId,
        public ?string $version,
        public ?string $state,
        public ?string $draftToken,
        public ?string $publishedAt,
    ) {}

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
