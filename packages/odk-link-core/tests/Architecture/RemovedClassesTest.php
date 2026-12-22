<?php

/*
 * P36 / L84: platform users get no accounts on ODK Central, and nothing in the package may
 * depend on the pre-C2 model namespace.
 */

it('has no class for platform user accounts on ODK Central', function (string $name) {
    $declared = array_filter(coreSourceFiles(), fn (string $path) => basename($path, '.php') === $name);

    expect($declared)->toBe([])
        ->and(class_exists("Stats4sd\\OdkLink\\Core\\Services\\OdkLinkServices\\{$name}"))->toBeFalse()
        ->and(trait_exists("Stats4sd\\OdkLink\\Core\\Services\\OdkLinkServices\\{$name}"))->toBeFalse()
        ->and(trait_exists("Stats4sd\\OdkLink\\Core\\Models\\OdkLink\\Traits\\{$name}"))->toBeFalse();
})->with(['OdkUserService', 'HasOdkCentralAccount']);

it('references nothing under the old Models\OdkLink namespace', function () {
    $referencing = array_filter(coreSourceFiles(), fn (string $path) => str_contains((string) file_get_contents($path), 'Models\\OdkLink'));

    expect(coreSourceFiles())->not->toBeEmpty()
        ->and(array_values($referencing))->toBe([]);
});

// C5a replaced the old ODK Central service with `Central\CentralClient` and its endpoints.
it('has none of the classes the rebuilt ODK Central client replaced', function (string $class) {
    $name = class_basename($class);
    $declared = array_filter(coreSourceFiles(), fn (string $path) => basename($path, '.php') === $name);

    expect($declared)->toBe([])
        ->and(class_exists($class))->toBeFalse()
        ->and(trait_exists($class))->toBeFalse();
})->with([
    'Stats4sd\OdkLink\Core\Services\OdkLinkService',
    'Stats4sd\OdkLink\Core\Services\OdkLinkServices\OdkProjectService',
    'Stats4sd\OdkLink\Core\Exceptions\OdkCentralRequestException',
    'Stats4sd\OdkLink\Core\Central\UnavailableWorkbookChecker',
]);

it('no longer names the single session cache key or the skipped-check issue', function () {
    $referencing = array_filter(coreSourceFiles(), function (string $path) {
        $source = (string) file_get_contents($path);

        return str_contains($source, "'odk-token'") || str_contains($source, 'central_check_skipped') || str_contains($source, 'centralChecked');
    });

    expect(array_values($referencing))->toBe([]);
});
