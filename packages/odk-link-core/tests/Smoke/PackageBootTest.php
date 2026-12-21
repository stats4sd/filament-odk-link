<?php

use Stats4sd\OdkLink\Core\Services\OdkLinkService;
use Stats4sd\OdkLink\Core\Services\XlsformTranslationHelper;

it('resolves the OdkLinkService as a singleton', function () {
    $a = app(OdkLinkService::class);
    $b = app(OdkLinkService::class);

    expect($a)->toBeInstanceOf(OdkLinkService::class)
        ->and($a)->toBe($b);
});

it('resolves the XlsformTranslationHelper as a singleton', function () {
    expect(app(XlsformTranslationHelper::class))
        ->toBeInstanceOf(XlsformTranslationHelper::class)
        ->toBe(app(XlsformTranslationHelper::class));
})->skip(retireWithApproval('F23', 'the singleton queried two removed tables in its constructor and is deleted; C3 header parsing replaces it'));

it('auto-registers every console command in src/Commands', function (string $signature) {
    expect(array_keys(Artisan::all()))->toContain($signature);
})->with([
    'odk:poll-for-odk-data',
    'odk:get-submissions-quietly',
    'odk:test-csv-media-generation',
    'app:update-xlsform-drafts',
    'app:generate-submissions',
    'odk:trs',
])->skip(retireWithApproval('L84', 'all six commands are removed and the directory scan is gone; superseded by tests/Unit/Console/CommandListTest.php'));

it('registers the submission update route', function () {
    expect(Route::has('submission.update'))->toBeTrue();
})->skip(retireWithApproval('P2 / L84', 'asserts the guest update route exists; superseded by tests/Unit/Http/RemovedRoutesTest.php'));
