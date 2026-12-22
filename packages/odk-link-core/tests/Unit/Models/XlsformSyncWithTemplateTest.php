<?php

/*
 * L21, L24: which content stands for a module in an owner's form. The template's, unless the module may be
 * replaced and the owner has a replacement.
 */

use Stats4sd\OdkLink\Core\Actions\CopyModuleForOwner;
use Stats4sd\OdkLink\Core\Actions\ReplaceModule;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedModule;
use Stats4sd\OdkLink\Core\Forms\ModuleContent;
use Stats4sd\OdkLink\Core\Forms\ModuleRow;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

beforeEach(function () {
    prepareImports();
    $this->template = importedTemplate();
    $this->team = Team::factory()->create();
    $this->form = formOf($this->template, $this->team);
});

it('uses only the template\'s content for a module that may not be replaced', function () {
    $module = baseModule($this->template, 'household');
    $content = new ModuleContent([new ModuleRow(name: 'own_question', type: 'text', columns: [], extra: [], texts: [])]);

    expect(fn () => app(ReplaceModule::class)->handle(asSystem(), $this->form, $module, $content))
        ->toThrow(fn (OwnerContentRefused $refused) => expect($refused->reason())->toBe(OwnerContentRefused::MODULE_NOT_REPLACEABLE))
        ->and(ModuleVariant::query()->whereNotNull('owner_id')->count())->toBe(0)
        ->and(resolveForm($this->form)->module('household')->source)->toBe(ResolvedModule::TEMPLATE);
});

it('uses the owner\'s replacement of a replaceable module when there is one, and the template\'s content when there is none', function () {
    $module = baseModule($this->template, 'crops');
    $module->update(['is_replaceable' => true]);
    $otherForm = formOf($this->template);

    expect(resolveForm($this->form)->module('crops')->source)->toBe(ResolvedModule::TEMPLATE);

    $replacement = app(CopyModuleForOwner::class)->handle(asSystem(), $this->form, $module);
    $resolved = resolveForm($this->form)->module('crops');

    expect($replacement->owner_id)->toBe($this->team->id)
        ->and($resolved->source)->toBe(ResolvedModule::REPLACEMENT)
        ->and($resolved->variantId)->toBe($replacement->id)
        ->and(resolvedModules($this->form))->toBe(['household', 'crops (replacement)', 'livelihoods', 'closing'])
        ->and(resolvedModules($otherForm))->toBe(['household', 'crops', 'livelihoods', 'closing']);
});
