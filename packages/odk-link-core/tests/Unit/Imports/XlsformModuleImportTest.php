<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use Stats4sd\OdkLink\Core\Imports\XlsformTemplate\XlsformModuleImport;
use Stats4sd\OdkLink\Core\Models\OdkLink\XlsformModule;

it('parses the modules out of a real XLSForm fixture', function () {
    $template = makeXlsformTemplate('Valid Test Form');

    (new XlsformModuleImport($template))->import(__DIR__ . '/../../fixtures/valid-form.xlsx');

    $modules = $template->xlsformModules()->get();

    expect($modules)->toHaveCount(3)
        ->and($modules->pluck('name'))->toContain('demographics', 'repeats')
        ->and($modules->first(fn (XlsformModule $m) => str_contains($m->name, 'Unspecified Module')))->not->toBeNull();
})->skip(restoreIn('C3', 'L15, L65', 'XlsformModuleImport was removed; re-point at the C3 import'));
