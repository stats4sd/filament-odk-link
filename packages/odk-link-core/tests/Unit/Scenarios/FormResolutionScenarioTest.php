<?php

/*
 * C4, end to end: two teams adapt their forms of one template, the template is replaced by its second
 * revision, and each form resolves to what its team chose over what the template now holds. Nothing one
 * team does reaches the other's form.
 */

use Stats4sd\OdkLink\Core\Actions\AddOwnerChoice;
use Stats4sd\OdkLink\Core\Actions\AddOwnerQuestion;
use Stats4sd\OdkLink\Core\Actions\ConfirmReplacement;
use Stats4sd\OdkLink\Core\Actions\CopyModuleForOwner;
use Stats4sd\OdkLink\Core\Actions\CreateOwnerModule;
use Stats4sd\OdkLink\Core\Actions\HideChoice;
use Stats4sd\OdkLink\Core\Actions\SetFormModules;
use Stats4sd\OdkLink\Core\Forms\ModuleRow;
use Stats4sd\OdkLink\Core\Forms\ProblemCode;
use Stats4sd\OdkLink\Core\Models\FormModule;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

beforeEach(fn () => prepareImports());

it('keeps each team\'s adaptations apart and over a replaced template', function () {
    $template = importedTemplate();
    baseModule($template, 'household')->update(['is_replaceable' => true]);
    baseList($template, 'crop_use')->update(['owners_may_add' => true, 'owners_may_hide' => true]);

    $adapting = formOf($template, Team::factory()->create());
    $plain = formOf($template, Team::factory()->create());
    baseModule($template, 'livelihoods')->update(['is_optional' => true]);

    // One team replaces a module, adds a question to it, adds a module of its own, leaves one out, and
    // changes a list.
    $replacement = app(CopyModuleForOwner::class)->handle(asSystem(), $adapting, baseModule($template, 'household'));
    app(AddOwnerQuestion::class)->handle(asSystem(), $adapting, $replacement, new ModuleRow(
        name: 'team_note',
        type: 'text',
        columns: [],
        extra: [],
        texts: ['label' => ['en' => 'Anything to add?']],
    ));
    $own = app(CreateOwnerModule::class)->handle(asSystem(), $adapting, 'team_extra', 'Team extra', baseModule($template, 'crops'));
    app(AddOwnerQuestion::class)->handle(asSystem(), $adapting, $own->variants()->sole(), new ModuleRow(
        name: 'team_code',
        type: 'integer',
        columns: [],
        extra: [],
        texts: ['label' => ['en' => 'Team code', 'fr' => 'Code', 'fr-SN' => 'Code']],
    ));
    app(SetFormModules::class)->handle(asSystem(), $adapting, FormModule::query()->where('form_id', $adapting->id)->orderBy('position')->get()
        ->map(fn (FormModule $selection): array => ['module' => $selection->module_id, 'included' => $selection->module->key !== 'livelihoods'])->all());
    app(AddOwnerChoice::class)->handle(asSystem(), $adapting, baseList($template, 'crop_use'), 'seed', ['en' => 'Seed', 'fr' => 'Semence', 'fr-SN' => 'Semence']);
    app(HideChoice::class)->handle(asSystem(), $adapting, baseChoice($template, 'crop_use', 'sale'));

    expect(resolvedModules($adapting))->toBe(['household (replacement)', 'crops', 'team_extra (own)', 'closing'])
        ->and(resolvedModules($plain))->toBe(['household', 'crops', 'livelihoods', 'closing'])
        ->and(resolvedChoices($plain, 'crop_use'))->toContain('sale', 'feed')->not->toContain('seed')
        ->and(resolvedChoices($adapting, 'crop_use'))->toContain('seed', 'feed')->not->toContain('sale')
        ->and(array_values(staleReasons($adapting, $plain)))->toBe([MarkFormsStale::MODULE_REPLACEMENT, null]);

    clearStale($adapting);

    // The template is replaced: `n_children` becomes `n_under5`, `assets` arrives, `crop_use/feed` goes.
    importWorkbook($template, workbookPath('template-v2.xlsx'));

    $adapted = resolveForm($adapting);

    expect(resolvedModules($plain))->toBe(['household', 'assets', 'crops', 'livelihoods', 'closing'])
        ->and(resolveForm($plain)->questionNames())->toContain('n_under5')->not->toContain('n_children', 'team_note', 'team_code')
        // the adapting team keeps its own content and order, and gains the new module where the template has it
        ->and(resolvedModules($adapting))->toBe(['household (replacement)', 'assets', 'crops', 'team_extra (own)', 'closing'])
        ->and($adapted->questionNames())->toContain('n_children', 'team_note', 'team_code', 'owns_livestock')->not->toContain('n_under5')
        ->and($adapted->module('household')->baseChanged)->toBeTrue()
        ->and(resolvedChoices($adapting, 'crop_use'))->toContain('seed')->not->toContain('sale', 'feed')
        ->and(validateForm($adapting)->codes())->toContain(ProblemCode::ReplacementBaseChanged->value)
        ->and(array_values(staleReasons($adapting, $plain)))->toBe([MarkFormsStale::TEMPLATE_IMPORT, MarkFormsStale::TEMPLATE_IMPORT]);

    app(ConfirmReplacement::class)->handle(asSystem(), $adapting, baseModule($template, 'household'));

    expect(resolveForm($adapting)->module('household')->baseChanged)->toBeFalse()
        ->and(validateForm($adapting)->codes())->not->toContain(ProblemCode::ReplacementBaseChanged->value);
});
