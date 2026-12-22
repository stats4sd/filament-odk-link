<?php

namespace Stats4sd\OdkLink\Core\Central;

use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;

/** A project as ODK Central describes it. */
final readonly class RemoteProject
{
    public function __construct(
        public int $id,
        public string $name,
        public ?string $description,
        public bool $archived,
    ) {}

    /**
     * @param  array<mixed>  $body
     *
     * @throws CentralRequestFailed `central_unexpected_response` when the id or the name is missing
     */
    public static function fromResponse(array $body): self
    {
        if (! is_int($body['id'] ?? null)) {
            throw CentralRequestFailed::missingKey('project', 'id');
        }

        if (! is_string($body['name'] ?? null)) {
            throw CentralRequestFailed::missingKey('project', 'name');
        }

        return new self(
            $body['id'],
            $body['name'],
            is_string($body['description'] ?? null) ? $body['description'] : null,
            // ODK Central leaves this null on a project that was never archived.
            ($body['archived'] ?? false) === true,
        );
    }
}
