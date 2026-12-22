<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;

/** The uploaded file is refused before anything reads it. The message is safe to show. */
class InvalidWorkbookUpload extends RuntimeException
{
    public const string MISSING = 'missing';

    public const string NOT_XLSX = 'not_xlsx';

    public const string TOO_LARGE = 'too_large';

    public const string EMPTY = 'empty';

    /** @param  array<string, scalar>  $params */
    public function __construct(private readonly string $reason, array $params = [])
    {
        parent::__construct((string) __("odk-link::import.upload.{$reason}", $params));
    }

    /** @param  array<string, scalar>  $params */
    public static function because(string $reason, array $params = []): self
    {
        return new self($reason, $params);
    }

    /** `missing`, `not_xlsx`, `too_large` or `empty`. */
    public function reason(): string
    {
        return $this->reason;
    }
}
