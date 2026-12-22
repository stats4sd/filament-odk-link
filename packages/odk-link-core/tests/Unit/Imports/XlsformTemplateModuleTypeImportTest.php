<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use Stats4sd\OdkLink\Core\Imports\XlsformTemplate\XlsformTemplateModuleTypeImport;
use Stats4sd\OdkLink\Core\Models\OdkLink\XlsformModule;

it('maps a row to an XlsformModule using the module column for name and label', function () {
    $module = (new XlsformTemplateModuleTypeImport)->model(['module' => 'demographics']);

    expect($module)->toBeInstanceOf(XlsformModule::class)
        ->and($module->name)->toBe('demographics')
        ->and($module->label)->toBe('demographics')
        ->and($module->updated_during_import)->toBeTrue();
})->skip(restoreIn('C3', 'L65', 'XlsformTemplateModuleTypeImport was removed; re-point at the C3 import'));

it('declares name as the upsert key', function () {
    expect((new XlsformTemplateModuleTypeImport)->uniqueBy())->toBe(['name']);
})->skip(retireWithApproval('F28', 'asserts an implementation detail of a removed importer, not behaviour'));
