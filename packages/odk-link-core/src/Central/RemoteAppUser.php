<?php

namespace Stats4sd\OdkLink\Core\Central;

use SensitiveParameter;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;

/**
 * An app user as ODK Central describes it. The token is the credential itself: it is never logged, never put in
 * an exception and never serialised, so this class has no array or JSON form.
 */
final readonly class RemoteAppUser
{
    /** @param  string|null  $token  Null once access was revoked on ODK Central while the app user is still listed. */
    public function __construct(
        public int $id,
        public string $displayName,
        #[SensitiveParameter]
        public ?string $token,
    ) {}

    /**
     * @param  array<mixed>  $body
     *
     * @throws CentralRequestFailed `central_unexpected_response` when the id or the display name is missing
     */
    public static function fromResponse(#[SensitiveParameter] array $body): self
    {
        if (! is_int($body['id'] ?? null)) {
            throw CentralRequestFailed::missingKey('app user', 'id');
        }

        if (! is_string($body['displayName'] ?? null)) {
            throw CentralRequestFailed::missingKey('app user', 'displayName');
        }

        $token = $body['token'] ?? null;

        return new self($body['id'], $body['displayName'], is_string($token) && $token !== '' ? $token : null);
    }
}
