<?php

/*
 * P36 / L84: platform users get no accounts on ODK Central, and nothing in the package may
 * depend on the pre-C2 model namespace.
 */

/** @return list<string> */
function coreSourceFiles(): array
{
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src')) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }

    return $files;
}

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
