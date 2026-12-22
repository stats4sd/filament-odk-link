<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;
use Throwable;

/**
 * A deploy or a publish could not go on, for a reason of the form itself and not of ODK Central as a whole.
 * The code is the failure code of the run and the message is its sentence: safe to show. What ODK Central
 * said, and the exception of a host listener, are kept for the operation and never put in the message.
 */
class DeploymentFailed extends RuntimeException
{
    /** ODK Central could not convert the workbook (400.15). */
    public const string FormRejectedByCentral = 'form_rejected_by_central';

    /** The draft on ODK Central expects a file the build does not carry. */
    public const string AttachmentNotSupplied = 'attachment_not_supplied';

    /** ODK Central has already published this version string, and it is not this build. */
    public const string VersionConflict = 'version_conflict';

    /** The form was closed between the start of the run and its job. */
    public const string FormClosed = 'form_closed';

    /** A listener of `Events\BuildingForm` threw. */
    public const string BuildingFormHookFailed = 'building_form_hook_failed';

    public const array Codes = [
        self::FormRejectedByCentral,
        self::AttachmentNotSupplied,
        self::VersionConflict,
        self::FormClosed,
        self::BuildingFormHookFailed,
    ];

    /**
     * @param  array<string, scalar|null>  $params  For the sentence.
     * @param  array{status?: int, code?: string, message?: string}|null  $central  ODK Central's answer, when it caused the failure.
     */
    public function __construct(
        private readonly string $failureCode,
        public readonly array $params = [],
        public readonly ?array $central = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct(OperationFailure::messageFor($failureCode, $params), previous: $previous);
    }

    public static function rejectedByCentral(CentralRequestFailed $failed): self
    {
        return new self(self::FormRejectedByCentral, central: $failed->central());
    }

    /** @param  list<string>  $names */
    public static function attachmentsNotSupplied(array $names): self
    {
        return new self(self::AttachmentNotSupplied, ['count' => count($names), 'names' => implode(', ', $names)]);
    }

    public static function versionConflict(CentralRequestFailed $failed): self
    {
        return new self(self::VersionConflict, central: $failed->central());
    }

    public static function formClosed(): self
    {
        return new self(self::FormClosed);
    }

    public static function hookFailed(Throwable $thrown): self
    {
        return new self(self::BuildingFormHookFailed, previous: $thrown);
    }

    /** One of `Codes`. */
    public function failureCode(): string
    {
        return $this->failureCode;
    }

    public function toOperationFailure(): OperationFailure
    {
        // A host listener's own exception is what an administrator needs to see on the operation.
        return new OperationFailure($this->failureCode, $this->params, $this->getPrevious() ?? $this, $this->central);
    }
}
