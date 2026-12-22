<?php

namespace Stats4sd\OdkLink\Core\Central;

use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;

/** One file a form draft expects, as ODK Central describes it. */
final readonly class RemoteAttachment
{
    /**
     * @param  bool  $exists  ODK Central can serve it: it holds the file, or the attachment is linked to an entity list.
     * @param  bool  $blobExists  ODK Central holds an uploaded file for it.
     * @param  bool  $datasetExists  It is linked to an entity list.
     * @param  ?string  $hash  ODK Central's MD5 of the uploaded file.
     */
    public function __construct(
        public string $name,
        public ?string $type,
        public bool $exists,
        public bool $blobExists,
        public bool $datasetExists,
        public ?string $hash,
    ) {}

    /**
     * @param  array<mixed>  $body
     *
     * @throws CentralRequestFailed `central_unexpected_response` when the name is missing
     */
    public static function fromResponse(array $body): self
    {
        if (! is_string($body['name'] ?? null)) {
            throw CentralRequestFailed::missingKey('form attachment', 'name');
        }

        $blobExists = ($body['blobExists'] ?? null) === true;
        $datasetExists = ($body['datasetExists'] ?? null) === true;

        return new self(
            name: $body['name'],
            type: is_string($body['type'] ?? null) ? $body['type'] : null,
            exists: ($body['exists'] ?? null) === true || $blobExists || $datasetExists,
            blobExists: $blobExists,
            datasetExists: $datasetExists,
            hash: is_string($body['hash'] ?? null) ? $body['hash'] : null,
        );
    }
}
