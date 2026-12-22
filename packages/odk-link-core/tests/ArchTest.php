<?php

use Maatwebsite\Excel\Concerns\Export;
use Stats4sd\OdkLink\Core\Tests\Architecture\ShippingBoundary;

it('will not use debugging functions')
    ->expect(['dd', 'dump', 'ray'])
    ->each->not->toBeUsed();

it('marks every export class as a Laravel Excel export')
    ->expect('Stats4sd\OdkLink\Core\Exports')
    ->classes()
    ->toImplement(Export::class);

it('keeps the workbook layer pure: no database, no model, no facade, no container')
    ->expect('Stats4sd\OdkLink\Core\Imports\Workbook')
    ->not->toUse([
        'Illuminate\Database',
        'Illuminate\Support\Facades',
        'Illuminate\Container',
        'Illuminate\Contracts\Container',
        'Illuminate\Foundation',
        'Stats4sd\OdkLink\Core\Models',
        'Stats4sd\OdkLink\Core\Actions',
        'Stats4sd\OdkLink\Core\Operations',
        'Stats4sd\OdkLink\Core\Services',
        'app',
        'resolve',
        'config',
        'DB',
    ]);

it('keeps every core namespace independent of host and UI dependencies')
    ->expect('Stats4sd\OdkLink\Core')
    ->not->toUse(['App', 'Filament', 'Livewire', 'Spatie\Permission', 'Stats4sd\FilamentTeamManagement', 'HaydenPierce\ClassFinder', 'Stats4sd\OdkLink\Filament', 'Stats4sd\FilamentOdkLink']);

it('enforces the boundary across every shipping PHP file including executable class strings', function () {
    $root = dirname(__DIR__);
    $violations = [];

    foreach (['src', 'database', 'config', 'routes', 'resources'] as $directory) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$directory}"));

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($root) + 1);

            foreach (ShippingBoundary::violations(file_get_contents($file->getPathname())) as $violation) {
                $violations[] = "{$relative}: {$violation}";
            }
        }
    }

    expect($violations)->toBe([]);
});

it('recognizes aliases fully qualified calls and executable strings while ignoring comments', function () {
    foreach ([
        '<?php use Filament\\Facades\\Filament as Panel;',
        '<?php \\Livewire\\Livewire::test();',
        '<?php return ["model" => \'App\\\\Models\\\\Team\'];',
        '<?php return \'Stats4sd\\\\OdkLink\\\\Core\\\\Tests\\\\Models\\\\Team\';',
        '<?php return \'Super Admin\';',
        '<?php use Stats4sd\\FilamentTeamManagement\\Models\\User;',
        '<?php $class::$method($submission);',
    ] as $source) {
        expect(ShippingBoundary::violations($source))->not->toBeEmpty();
    }

    expect(ShippingBoundary::violations('<?php // use App\\Models\\Team;' . "\n" . '/** Filament\\Facades\\Filament */'))->toBe([]);
});

/*
 * `Collection::map()` passes the key as the second argument, which `intval()` takes as the number base:
 * `collect(['5', '7'])->map(intval(...))` is `[5, 0]`. Cast in a closure instead.
 */
it('never maps a collection with a native function that takes a second argument', function () {
    $violations = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/src')) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php' && preg_match('/->map\((intval|round|trim|explode|json_decode)\(\.\.\.\)\)/', (string) file_get_contents($file->getPathname())) === 1) {
            $violations[] = $file->getFilename();
        }
    }

    expect($violations)->toBe([]);
});
