<?php

namespace Stats4sd\OdkLink\Core\Exceptions;

use RuntimeException;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;

/**
 * A project could not be given to an owner on ODK Central, for a reason that asking again will not change by
 * itself. The reason is also an operation failure code, so its sentence is under `operations.failures`.
 */
class ProvisioningRefused extends RuntimeException
{
    public const string ProjectMissingOnCentral = 'project_missing_on_central';

    public const string ProjectArchived = 'project_archived';

    public const string ProvisioningBusy = 'provisioning_busy';

    public const array Reasons = [self::ProjectMissingOnCentral, self::ProjectArchived, self::ProvisioningBusy];

    public function __construct(private readonly string $reason)
    {
        parent::__construct(OperationFailure::messageFor($reason));
    }

    public static function because(string $reason): self
    {
        return new self($reason);
    }

    /** `project_missing_on_central`, `project_archived` or `provisioning_busy`. */
    public function reason(): string
    {
        return $this->reason;
    }
}
