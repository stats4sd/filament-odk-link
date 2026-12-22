<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;

/** The file given for an attachment is refused before anything stores it. The message is safe to show. */
class InvalidAttachmentUpload extends RuntimeException
{
    public const string UNREADABLE = 'unreadable';

    public const string TOO_LARGE = 'too_large';

    /** @param  array<string, scalar>  $params */
    public function __construct(private readonly string $reason, array $params = [])
    {
        parent::__construct((string) __("odk-link::forms.attachment_upload.{$reason}", $params));
    }

    /** @param  array<string, scalar>  $params */
    public static function because(string $reason, array $params = []): self
    {
        return new self($reason, $params);
    }

    /** `unreadable` or `too_large`. */
    public function reason(): string
    {
        return $this->reason;
    }
}
