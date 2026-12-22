<?php

/*
 * C6 design, section 10: what a deploy or a publish refuses or fails with travels as a reason or a code and
 * is shown as a translated sentence. Every reason and code has its sentence, src raises only those that
 * exist, and the sentence is the message, so nothing ODK Central or a host listener said reaches a user.
 */

use Stats4sd\OdkLink\Core\Central\CentralFailure;
use Stats4sd\OdkLink\Core\Exceptions\BuildRefused;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\DeploymentFailed;
use Stats4sd\OdkLink\Core\Exceptions\DeployRefused;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;

it('has a sentence under forms.refusals for every reason a deploy is refused', function (string $reason) {
    $refused = DeployRefused::because($reason);

    expect($refused->reason())->toBe($reason)
        ->and(trans("odk-link::forms.refusals.{$reason}"))->not->toBe("odk-link::forms.refusals.{$reason}")
        ->and($refused->getMessage())->toBe(trans("odk-link::forms.refusals.{$reason}"))
        ->and($refused->getMessage())->not->toMatch('/:[a-z_]+\b/');
})->with(DeployRefused::Reasons);

it('has a sentence under operations.failures for every code a deployment fails with', function (string $code) {
    $params = ['count' => 2, 'names' => 'households.csv, plots.csv'];
    $sentence = trans("odk-link::operations.failures.{$code}", $params);

    expect($sentence)->not->toBe("odk-link::operations.failures.{$code}")
        ->and($sentence)->not->toMatch('/:[a-z_]+\b/')
        ->and((new DeploymentFailed($code, $params))->getMessage())->toBe($sentence)
        ->and((new DeploymentFailed($code, $params))->failureCode())->toBe($code);
})->with([...DeploymentFailed::Codes, BuildRefused::FORM_INVALID, BuildRefused::BUILD_INPUTS_CHANGED]);

it('lists every constant of the refusal and of the failure', function () {
    $strings = fn (string $class): array => array_values(array_filter((new ReflectionClass($class))->getConstants(), is_string(...)));

    expect($strings(DeployRefused::class))->toBe(DeployRefused::Reasons)->toBe(['form_closed', 'draft_not_current'])
        ->and($strings(DeploymentFailed::class))->toBe(DeploymentFailed::Codes)
        ->toBe(['form_rejected_by_central', 'attachment_not_supplied', 'version_conflict', 'form_closed', 'building_form_hook_failed']);
});

it('raises only reasons and codes that exist, never a bare string', function () {
    $sources = implode('', array_map(fn (string $path) => (string) file_get_contents($path), coreSourceFiles()));

    expect($sources)->not->toMatch('/DeployRefused::because\(\s*[\'"]/')
        ->and($sources)->not->toMatch('/new DeployRefused\(\s*[\'"]/')
        ->and($sources)->not->toMatch('/new DeploymentFailed\(\s*[\'"]/');

    preg_match_all('/DeployRefused::because\(DeployRefused::([A-Za-z]+)\)/', $sources, $found);
    $raised = array_unique($found[1]);
    sort($raised);

    expect($raised)->toBe(['DraftNotCurrent', 'FormClosed']);
});

it('keeps what ODK Central said and a listener\'s own exception for the operation, and out of the message', function () {
    $central = new CentralRequestFailed(CentralFailure::Conflict, 'POST', '/projects/1/forms/synthetic/draft/publish', 409, '409.6', 'A resource already exists with version value(s) of synthetic-secret-version.');
    $conflict = OperationFailure::fromThrowable(DeploymentFailed::versionConflict($central));
    $hook = OperationFailure::fromThrowable(DeploymentFailed::hookFailed(new DomainException('The host said something private.')));

    expect($conflict->code)->toBe('version_conflict')
        ->and($conflict->central['code'])->toBe('409.6')
        ->and(DeploymentFailed::versionConflict($central)->getMessage())->not->toContain('synthetic-secret-version')
        ->and($hook->code)->toBe('building_form_hook_failed')
        ->and($hook->exception)->toBeInstanceOf(DomainException::class)
        ->and(DeploymentFailed::hookFailed(new DomainException('The host said something private.'))->getMessage())->not->toContain('private');
});
