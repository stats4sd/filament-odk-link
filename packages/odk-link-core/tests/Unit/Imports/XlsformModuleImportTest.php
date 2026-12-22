<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use Stats4sd\OdkLink\Core\Imports\XlsformTemplate\XlsformModuleImport;
use Stats4sd\OdkLink\Core\Models\OdkLink\XlsformModule;

it('creates a generic "Unspecified Module" for rows with no module, preserving order', function () {
    $template = makeXlsformTemplate('My Form');

    (new XlsformModuleImport($template))->collection(collect([
        ['module' => 'intro', 'type' => 'text', 'name' => 'q1'],
        ['module' => 'intro', 'type' => 'text', 'name' => 'q2'],
        ['type' => 'note', 'name' => 'n1'],                              // no module → generic
        ['module' => 'demographics', 'type' => 'integer', 'name' => 'age'],
    ]));

    $modules = $template->xlsformModules()->orderBy('default_order')->get();

    expect($modules->pluck('name')->all())->toBe([
        'intro',
        'My Form - Unspecified Module 3',
        'demographics',
    ])
        ->and($modules->pluck('default_order')->all())->toBe([1, 2, 3]);
})->skip(retireWithApproval('F28', 'asserts the generic unnamed-module defect'));

it('stores the type_name combos of each module in row_names', function () {
    $template = makeXlsformTemplate('My Form');

    (new XlsformModuleImport($template))->collection(collect([
        ['module' => 'intro', 'type' => 'text', 'name' => 'q1'],
        ['module' => 'intro', 'type' => 'select_one yn', 'name' => 'q2'],
    ]));

    $intro = $template->xlsformModules()->firstWhere('name', 'intro');

    expect($intro->row_names->all())->toBe(['text_q1', 'select_one yn_q2']);
})->skip(retireWithApproval('F28', 'asserts an implementation detail of a removed importer, not behaviour'));

it('leaves a gap in the ordering after a module that can be extended', function () {
    $template = makeXlsformTemplate('My Form');

    (new XlsformModuleImport($template))->collection(collect([
        ['module' => 'base', 'type' => 'text', 'name' => 'q1', 'localisable_module' => 'extend'],
        ['module' => 'next', 'type' => 'text', 'name' => 'q2'],
    ]));

    $base = $template->xlsformModules()->firstWhere('name', 'base');
    $next = $template->xlsformModules()->firstWhere('name', 'next');

    // 'base' takes order 1; because it can be extended, order jumps to 3 for 'next'.
    expect($base->can_be_extended)->toBeTrue()
        ->and($base->default_order)->toBe(1)
        ->and($next->default_order)->toBe(3);
})->skip(retireWithApproval('D19', 'extension variants are out of the first release'));

it('parses the modules out of a real XLSForm fixture', function () {
    $template = makeXlsformTemplate('Valid Test Form');

    (new XlsformModuleImport($template))->import(__DIR__ . '/../../fixtures/valid-form.xlsx');

    $modules = $template->xlsformModules()->get();

    expect($modules)->toHaveCount(3)
        ->and($modules->pluck('name'))->toContain('demographics', 'repeats')
        ->and($modules->first(fn (XlsformModule $m) => str_contains($m->name, 'Unspecified Module')))->not->toBeNull();
})->skip(restoreIn('C3', 'L15, L65', 'XlsformModuleImport was removed; re-point at the C3 import'));
