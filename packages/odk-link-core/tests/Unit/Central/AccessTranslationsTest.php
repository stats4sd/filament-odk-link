<?php

/*
 * C5 design, section 6.3: a refusal a user can cause for an app user travels as a reason and is shown as a
 * translated sentence. Every reason has its sentence, every sentence has a reason, and src raises only
 * reasons that exist. The provisioning refusals have their sentences under `operations.failures`, because a
 * job can fail with them.
 */

use Stats4sd\OdkLink\Core\Exceptions\AppUserRefused;
use Stats4sd\OdkLink\Core\Exceptions\ProvisioningRefused;

it('has a sentence for every reason an app user request is refused, and no sentence without a reason', function () {
    $translated = array_keys(trans('odk-link::access.refusals'));
    $reasons = AppUserRefused::Reasons;

    sort($translated);
    sort($reasons);

    expect($translated)->toBe($reasons)
        ->and($reasons)->toBe(['display_name_invalid', 'display_name_taken', 'not_available', 'revoked', 'shared_has_every_form']);
});

it('gives the sentence as the message of the refusal, with no placeholder left in it', function (string $reason) {
    $refused = AppUserRefused::because($reason);

    expect($refused->reason())->toBe($reason)
        ->and($refused->getMessage())->toBe(trans("odk-link::access.refusals.{$reason}"))
        ->and($refused->getMessage())->not->toContain('odk-link::')
        ->and($refused->getMessage())->not->toMatch('/:[a-z_]+\b/');
})->with(AppUserRefused::Reasons);

it('lists every reason constant of the refusal in Reasons', function () {
    $constants = array_filter(
        (new ReflectionClass(AppUserRefused::class))->getConstants(),
        fn (mixed $value) => is_string($value),
    );

    expect(array_values($constants))->toBe(AppUserRefused::Reasons);
});

it('raises only reasons that exist, never a bare string', function () {
    $sources = implode('', array_map(fn (string $path) => (string) file_get_contents($path), coreSourceFiles()));

    expect($sources)->not->toMatch('/AppUserRefused::because\(\s*[\'"]/')
        ->and($sources)->not->toMatch('/new AppUserRefused\(\s*[\'"]/');

    preg_match_all('/AppUserRefused::because\(AppUserRefused::([A-Za-z]+)\)/', $sources, $found);

    $raised = array_unique($found[1]);
    sort($raised);

    expect($raised)->toBe(['DisplayNameInvalid', 'DisplayNameTaken', 'NotAvailable', 'Revoked', 'SharedHasEveryForm']);
});

it('has a sentence under operations.failures for every reason provisioning is refused', function (string $reason) {
    expect(trans("odk-link::operations.failures.{$reason}"))->not->toBe("odk-link::operations.failures.{$reason}")
        ->and(ProvisioningRefused::because($reason)->getMessage())->toBe(trans("odk-link::operations.failures.{$reason}"));
})->with(ProvisioningRefused::Reasons);
