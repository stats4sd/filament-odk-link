<?php

use Stats4sd\OdkLink\Core\Services\OdkLinkService;

it('resolves the OdkLinkService as a singleton', function () {
    $a = app(OdkLinkService::class);
    $b = app(OdkLinkService::class);

    expect($a)->toBeInstanceOf(OdkLinkService::class)
        ->and($a)->toBe($b);
});
