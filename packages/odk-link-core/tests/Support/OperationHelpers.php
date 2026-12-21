<?php

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;
use Stats4sd\OdkLink\Core\Operations\OperationHandle;
use Stats4sd\OdkLink\Core\Operations\Operations;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Tests\Models\User;

function operations(): Operations
{
    return app(Operations::class);
}

/** Starts a run as the system, or as the given user. No job is dispatched unless one is passed. */
function startOperation(OperationType $type = OperationType::TemplateImport, ?Model $subject = null, ?User $by = null, ?Closure $job = null): Operation
{
    return operations()->start(
        $type,
        $subject ?? Template::factory()->create(),
        $by === null ? Actor::system('package test') : Actor::user($by),
        job: $job,
    );
}

/** Starts a run and claims it, as a worker would. */
function claimedOperation(OperationType $type = OperationType::TemplateImport, ?Model $subject = null, ?User $by = null): OperationHandle
{
    return operations()->claim(startOperation($type, $subject, $by)->id);
}

/** Starts, claims and fails a run on the subject with the given failure. */
function failOperation(Model $subject, OperationFailure $failure, OperationType $type = OperationType::TemplateImport, ?User $by = null): Operation
{
    $handle = claimedOperation($type, $subject, $by);

    operations()->fail($handle, $failure);

    return Operation::query()->findOrFail($handle->operationId);
}
