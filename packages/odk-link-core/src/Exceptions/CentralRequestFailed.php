<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;
use Stats4sd\OdkLink\Core\Central\CentralFailure;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;
use Throwable;

/**
 * A request to ODK Central did not succeed. The message is built from the method, the path and the failure
 * code only: never a request body, a header, a query string or a secret.
 */
final class CentralRequestFailed extends RuntimeException
{
    public const string NotFoundCode = '404.1';

    public const string AlreadyExistsCode = '409.3';

    /**
     * @param  string  $path  Redacted, with no query string.
     * @param  string|null  $centralCode  ODK Central's own code as it wrote it, for example `409.3`.
     * @param  string|null  $centralMessage  Redacted.
     * @param  bool  $outcomeUnknown  A write that may or may not have happened: the caller reconciles by reading.
     * @param  array<mixed>|null  $centralDetails  The `details` of ODK Central's problem, not redacted. Never stored or shown as it is.
     */
    public function __construct(
        public readonly CentralFailure $failure,
        public readonly string $method,
        public readonly string $path,
        public readonly ?int $status = null,
        public readonly ?string $centralCode = null,
        public readonly ?string $centralMessage = null,
        public readonly bool $outcomeUnknown = false,
        ?Throwable $previous = null,
        public readonly ?array $centralDetails = null,
    ) {
        parent::__construct(
            trim("ODK Central request failed ({$failure->value}): {$method} {$path}") . ($outcomeUnknown ? ' (outcome unknown)' : ''),
            previous: $previous,
        );
    }

    /** A 2xx body without a key the platform reads. */
    public static function missingKey(string $what, string $key): self
    {
        return new self(CentralFailure::UnexpectedResponse, 'READ', "{$what}.{$key}", 200);
    }

    /** Central's own "no such resource", not the 404 page of a proxy in front of it. */
    public function isNotFound(): bool
    {
        return $this->centralCode === self::NotFoundCode;
    }

    public function isAlreadyExists(): bool
    {
        return $this->centralCode === self::AlreadyExistsCode;
    }

    /** The short sentence a user sees. */
    public function userMessage(): string
    {
        return OperationFailure::messageFor($this->failure->value);
    }

    /**
     * ODK Central's answer, for the failure entry of a run.
     *
     * @return array{status?: int, code?: string, message?: string}
     */
    public function central(): array
    {
        return array_filter([
            'status' => $this->status,
            'code' => $this->centralCode,
            'message' => $this->centralMessage,
        ], fn (int | string | null $value): bool => $value !== null);
    }

    public function toOperationFailure(): OperationFailure
    {
        return new OperationFailure(
            $this->failure->value,
            exception: $this,
            central: $this->central(),
            global: $this->failure->isGlobal(),
        );
    }
}
