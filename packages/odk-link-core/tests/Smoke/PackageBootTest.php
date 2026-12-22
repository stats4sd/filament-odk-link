<?php

use Stats4sd\OdkLink\Core\Central\CentralSessions;
use Stats4sd\OdkLink\Core\Central\CentralWorkbookChecker;
use Stats4sd\OdkLink\Core\Central\WorkbookChecker;

it('resolves the workbook checker as a singleton, bound to the ODK Central checker', function () {
    $a = app(WorkbookChecker::class);
    $b = app(WorkbookChecker::class);

    expect($a)->toBeInstanceOf(CentralWorkbookChecker::class)
        ->and($a)->toBe($b)
        ->and(app(CentralSessions::class))->toBe(app(CentralSessions::class));
});
