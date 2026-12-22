<?php

use Filament\Support\Facades\FilamentAsset;
use Stats4sd\OdkLink\Core\Central\CentralWorkbookChecker;
use Stats4sd\OdkLink\Core\Central\WorkbookChecker;
use Stats4sd\OdkLink\Core\Contracts\OperationNotifier;
use Stats4sd\OdkLink\Core\OdkLinkCoreServiceProvider;
use Stats4sd\OdkLink\Filament\Support\FilamentOperationNotifier;

it('registers core through the UI provider and binds the Filament notifier', function () {
    expect(app()->getProviders(OdkLinkCoreServiceProvider::class))->toHaveCount(1)
        ->and(app(WorkbookChecker::class))->toBeInstanceOf(CentralWorkbookChecker::class)
        ->and(app(OperationNotifier::class))->toBeInstanceOf(FilamentOperationNotifier::class);
});

it('registers the package view directory under the odk-link namespace', function () {
    $hints = view()->getFinder()->getHints();

    expect($hints)->toHaveKey('odk-link')
        ->and(collect($hints['odk-link'])->map(fn (string $path) => realpath($path))->all())
        ->toContain(realpath(__DIR__ . '/../../resources/views'));
});

it('registers the package stylesheet and no script asset', function () {
    $styles = FilamentAsset::getStyles(['stats4sd/odk-link-filament']);

    expect($styles)->toHaveCount(1)
        ->and($styles[0]->getId())->toBe('odk-link-styles')
        ->and(file_exists($styles[0]->getPath()))->toBeTrue()
        ->and(FilamentAsset::getScripts(['stats4sd/odk-link-filament']))->toBeEmpty();
});
