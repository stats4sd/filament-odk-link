<?php

/*
 * C5 design, section 3.3: a failed request to ODK Central and a refused provisioning keep their own code when
 * they end an operation, so the user reads why and an outage of ODK Central notifies once whatever it
 * interrupted.
 */

use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Lang;
use Stats4sd\OdkLink\Core\Central\CentralFailure;
use Stats4sd\OdkLink\Core\Exceptions\BuildRefused;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\ProvisioningRefused;
use Stats4sd\OdkLink\Core\Host\HostEnvironment;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;

function centralRequestFailed(CentralFailure $failure, ?int $status = null, ?string $code = null, ?string $message = null): CentralRequestFailed
{
    return new CentralRequestFailed($failure, 'POST', '/projects/7/forms', $status, $code, $message);
}

it('gives a failed request to ODK Central the code of its failure, with what ODK Central said', function () {
    $failure = OperationFailure::fromThrowable($failed = centralRequestFailed(CentralFailure::Conflict, 409, '409.3', 'A resource already exists.'));

    expect($failure->code)->toBe('central_conflict')
        ->and($failure->central)->toBe(['status' => 409, 'code' => '409.3', 'message' => 'A resource already exists.'])
        ->and($failure->exception)->toBe($failed)
        ->and($failure->global)->toBeFalse();
});

it('leaves out of the central detail what ODK Central did not say', function () {
    expect(OperationFailure::fromThrowable(centralRequestFailed(CentralFailure::Unreachable))->central)->toBe([])
        ->and(OperationFailure::fromThrowable(centralRequestFailed(CentralFailure::Unavailable, 503))->central)->toBe(['status' => 503]);
});

it('groups a failure that is ODK Central\'s own state under one cause, and a failure of one item under the item', function (CentralFailure $failure, bool $global) {
    $operation = Operation::factory()->make(['subject_type' => 'template', 'subject_id' => 12]);

    $operationFailure = OperationFailure::fromThrowable(centralRequestFailed($failure));

    expect($operationFailure->global)->toBe($global)
        ->and($failure->isGlobal())->toBe($global)
        ->and($operationFailure->causeKey($operation))->toBe($global
            ? "global:{$failure->value}"
            : "template:12:{$operation->type->value}:{$failure->value}");
})->with([
    'not configured' => [CentralFailure::NotConfigured, true],
    'unreachable' => [CentralFailure::Unreachable, true],
    'unavailable' => [CentralFailure::Unavailable, true],
    'authentication failed' => [CentralFailure::AuthenticationFailed, true],
    'forbidden' => [CentralFailure::Forbidden, true],
    'unexpected response' => [CentralFailure::UnexpectedResponse, true],
    'not found' => [CentralFailure::NotFound, false],
    'conflict' => [CentralFailure::Conflict, false],
    'rejected' => [CentralFailure::Rejected, false],
]);

it('names the failure of every status', function (int $status, CentralFailure $failure) {
    expect(CentralFailure::fromStatus($status))->toBe($failure);
})->with([
    [401, CentralFailure::AuthenticationFailed],
    [403, CentralFailure::Forbidden],
    [404, CentralFailure::NotFound],
    [409, CentralFailure::Conflict],
    [400, CentralFailure::Rejected],
    [413, CentralFailure::Rejected],
    [422, CentralFailure::Rejected],
    [408, CentralFailure::Unavailable],
    [429, CentralFailure::Unavailable],
    [500, CentralFailure::Unavailable],
    [501, CentralFailure::Unavailable],
    [503, CentralFailure::Unavailable],
    [302, CentralFailure::UnexpectedResponse],
]);

it('gives a refused provisioning its reason as the code, under the item it was for', function (string $reason) {
    $failure = OperationFailure::fromThrowable(ProvisioningRefused::because($reason));

    expect($failure->code)->toBe($reason)
        ->and($failure->global)->toBeFalse()
        ->and($failure->central)->toBeNull()
        ->and($failure->message())->toBe(__("odk-link::operations.failures.{$reason}"));
})->with(ProvisioningRefused::Reasons);

it('reads a missing ODK Central URL or account as central_not_configured, one cause for the platform', function (MissingPrecondition $missing) {
    $failure = OperationFailure::fromThrowable($missing);

    expect($failure->code)->toBe('central_not_configured')
        ->and($failure->global)->toBeTrue()
        ->and($failure->causeKey(Operation::factory()->make()))->toBe('global:central_not_configured');
})->with([
    'no URL' => [fn () => MissingPrecondition::because(HostEnvironment::centralUrlMissing())],
    'no credentials' => [fn () => MissingPrecondition::because(HostEnvironment::centralCredentialsMissing())],
]);

it('keeps every other exception as it was read before', function () {
    expect(OperationFailure::fromThrowable(MissingPrecondition::because(HostEnvironment::platformProjectMissing(44)))->code)->toBe('unexpected')
        ->and(OperationFailure::fromThrowable(new RuntimeException('Anything else.'))->code)->toBe('unexpected')
        ->and(OperationFailure::fromThrowable(new MaxAttemptsExceededException)->code)->toBe('timed_out');
});

it('has a sentence of its own for every new code', function (string $code) {
    expect(Lang::has("odk-link::operations.failures.{$code}"))->toBeTrue()
        ->and(OperationFailure::messageFor($code))->not->toBe(OperationFailure::messageFor('unexpected'))
        ->and(OperationFailure::messageFor($code))->not->toContain(':');
})->with([
    ...array_map(fn (CentralFailure $failure) => $failure->value, CentralFailure::cases()),
    ...ProvisioningRefused::Reasons,
    BuildRefused::BUILD_INPUTS_CHANGED,
]);

it('gives a refused build its reason as the code, under the form it was for', function () {
    $refused = BuildRefused::inputsChanged('logo.png');
    $failure = OperationFailure::fromThrowable($refused);

    expect([$failure->code, $failure->params, $failure->global, $failure->central])->toBe(['build_inputs_changed', ['name' => 'logo.png'], false, null])
        ->and($failure->message())->toBe($refused->getMessage())
        ->and(OperationFailure::messageFor(BuildRefused::FORM_INVALID, ['count' => 2]))->toBe('The form has 2 problem(s) that must be fixed before it can be sent to ODK Central.');
});
