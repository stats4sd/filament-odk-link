<?php

/*
 * Section 9.2, L20, A1 and D15: an administrator decides whether a template module is optional and whether it
 * is replaceable, independently. A mandatory module cannot be left out of a form, and a module owners have
 * replaced cannot stop being replaceable.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Actions\CreateForm;
use Stats4sd\OdkLink\Core\Actions\SetModuleSettings;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\ModuleSettingsRefused;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormModule;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

function setModuleSettings(Module $module, bool $isOptional, bool $isReplaceable, ?string $label = null, ?Actor $by = null): Module
{
    return app(SetModuleSettings::class)->handle($by ?? Actor::system('package test'), $module, $isOptional, $isReplaceable, $label);
}

function teamForm(Module $module): Form
{
    return app(CreateForm::class)->handle(Actor::system('package test'), $module->template, Team::factory()->create());
}

function selectionOf(Form $form, Module $module): FormModule
{
    return FormModule::query()->where('form_id', $form->id)->where('module_id', $module->id)->firstOrFail();
}

it('is guarded as a change to templates', function () {
    $module = baseModule(templateWithModules(attributes: ['owner_id' => Team::factory()->create()->id]), 'crops');

    expectGuarded(fn (Actor $by) => setModuleSettings($module, true, false, by: $by), Ability::TemplatesManage, $module, Access::Change);
});

it('sets optional and replaceable independently, and leaves the other modules alone', function (bool $isOptional, bool $isReplaceable) {
    $template = templateWithModules();
    $crops = baseModule($template, 'crops');

    $returned = setModuleSettings($crops, $isOptional, $isReplaceable);

    expect($returned->is($crops))->toBeTrue()
        ->and($crops->refresh()->only(['is_optional', 'is_replaceable', 'label']))->toBe(['is_optional' => $isOptional, 'is_replaceable' => $isReplaceable, 'label' => 'crops'])
        ->and(baseModule($template, 'household')->only(['is_optional', 'is_replaceable']))->toBe(['is_optional' => false, 'is_replaceable' => false]);
})->with([
    'optional only' => [true, false],
    'replaceable only' => [false, true],
    'both' => [true, true],
]);

it('changes one flag and keeps the other', function () {
    $crops = baseModule(templateWithModules(), 'crops');
    setModuleSettings($crops, true, true);

    setModuleSettings($crops, false, true);

    expect($crops->refresh()->only(['is_optional', 'is_replaceable']))->toBe(['is_optional' => false, 'is_replaceable' => true]);
});

it('sets the label when one is given and keeps it otherwise', function () {
    $crops = baseModule(templateWithModules(), 'crops');

    setModuleSettings($crops, false, false, '  Crops grown  ');
    setModuleSettings($crops, true, false);

    expect($crops->refresh()->only(['label', 'key', 'is_optional']))->toBe(['label' => 'Crops grown', 'key' => 'crops', 'is_optional' => true]);
});

it('refuses an empty label and one that is too long, and changes nothing', function (string $label) {
    $crops = baseModule(templateWithModules(), 'crops');

    expect(fn () => setModuleSettings($crops, true, true, $label))->toThrow(InvalidArgumentException::class)
        ->and($crops->refresh()->only(['label', 'is_optional', 'is_replaceable']))->toBe(['label' => 'crops', 'is_optional' => false, 'is_replaceable' => false]);
})->with(['empty' => [''], 'spaces' => ['   '], '256 characters' => [str_repeat('a', 256)]]);

it('refuses a module an owner created', function () {
    $team = Team::factory()->create();
    $module = Module::factory()->ownedBy($team)->create(['template_id' => templateWithModules()->id]);

    expect(fn () => setModuleSettings($module, true, true))
        ->toThrow(fn (ModuleSettingsRefused $refusal) => expect($refusal->reason())->toBe('owner_module')
            ->and($refusal->getMessage())->toBe(trans_choice('odk-link::import.refusals.owner_module', 0)))
        ->and($module->refresh()->only(['is_optional', 'is_replaceable']))->toBe(['is_optional' => false, 'is_replaceable' => false]);
});

it('refuses to stop a module being replaceable while owners have replaced it, and names them to the caller only', function () {
    $crops = baseModule(templateWithModules(), 'crops');
    setModuleSettings($crops, false, true);
    $teams = Team::factory()->count(2)->create();
    $teams->each(fn (Team $team) => ModuleVariant::factory()->replacementFor($team)->create(['module_id' => $crops->id]));

    expect(fn () => setModuleSettings($crops, true, false, 'Renamed'))
        ->toThrow(fn (ModuleSettingsRefused $refusal) => expect($refusal->reason())->toBe('replacements_exist')
            ->and($refusal->ownerIds)->toBe($teams->modelKeys())
            ->and($refusal->getMessage())->toBe('2 owners have replaced this module, so it must stay replaceable.')
            ->and($refusal->getMessage())->not->toContain($teams[0]->name))
        // Nothing of the request was applied: not the other flag, not the label.
        ->and($crops->refresh()->only(['is_optional', 'is_replaceable', 'label']))->toBe(['is_optional' => false, 'is_replaceable' => true, 'label' => 'crops']);

    // Still replaceable is no change, so the replacements are not in the way of the other flag.
    setModuleSettings($crops, true, true);

    expect($crops->refresh()->is_optional)->toBeTrue();
});

it('lets a module stop being replaceable once no owner has replaced it', function () {
    $crops = baseModule(templateWithModules(), 'crops');
    setModuleSettings($crops, false, true);
    // The template's own content of the module is not a replacement.
    ModuleVariant::factory()->create(['module_id' => $crops->id]);

    setModuleSettings($crops, false, false);

    expect($crops->refresh()->is_replaceable)->toBeFalse();
});

it('puts a module that becomes mandatory back into the forms that left it out, and marks those forms only', function () {
    $this->freezeSecond();
    $template = templateWithModules(['household', '?crops', '?closing']);
    $crops = baseModule($template, 'crops');
    $leftOut = teamForm($crops);
    $included = teamForm($crops);
    selectionOf($included, $crops)->update(['included' => true]);
    $otherTemplateForm = teamForm(baseModule(templateWithModules(['?crops']), 'crops'));

    setModuleSettings($crops, false, false);

    expect(selectionsOf($leftOut))->toBe(['household', 'crops', '!closing'])
        ->and(selectionsOf($included))->toBe(['household', 'crops', '!closing'])
        ->and($leftOut->refresh()->only(['stale_since', 'stale_reason']))->toEqual(['stale_since' => now(), 'stale_reason' => 'module_settings'])
        ->and($included->refresh()->stale_since)->toBeNull()
        ->and(selectionsOf($otherTemplateForm))->toBe(['!crops'])
        ->and($otherTemplateForm->refresh()->stale_since)->toBeNull();
});

it('changes no form when a module becomes optional or changes whether it is replaceable', function () {
    $crops = baseModule(templateWithModules(['household', 'crops']), 'crops');
    $form = teamForm($crops);
    $before = DB::table('odk_form_modules')->where('form_id', $form->id)->orderBy('id')->get()->all();

    setModuleSettings($crops, true, true);

    expect(DB::table('odk_form_modules')->where('form_id', $form->id)->orderBy('id')->get()->all())->toEqual($before)
        ->and(selectionsOf($form))->toBe(['household', 'crops'])
        ->and($form->refresh()->stale_since)->toBeNull();
});

it('writes nothing and marks nothing when the values are the ones the module has', function () {
    $crops = baseModule(templateWithModules(['household', '?crops']), 'crops');
    $form = teamForm($crops);
    $this->travel(1)->hours();
    $before = (array) DB::table('odk_modules')->where('id', $crops->id)->sole();

    setModuleSettings($crops, true, false, 'crops');

    expect((array) DB::table('odk_modules')->where('id', $crops->id)->sole())->toBe($before)
        ->and(selectionsOf($form))->toBe(['household', '!crops'])
        ->and($form->refresh()->stale_since)->toBeNull();
});
