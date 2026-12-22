<?php

/* C4 design, section 4 (L51, F6): an owner chooses which modules its form includes, and their order. */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Actions\SetFormModules;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormModule;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

/**
 * Sets the form's modules. Each is named as `selectionsOf()` gives it (`key`, `!key` for one left out,
 * `own:key` for the owner's own), or given as the action takes it.
 *
 * @param  list<string|array{module: int, included: bool}>  $modules
 */
function setFormModules(Form $form, array $modules, ?Actor $by = null): Form
{
    $selections = array_map(function (string | array $named) use ($form): array {
        if (is_array($named)) {
            return $named;
        }

        $key = ltrim($named, '!');
        $isOwn = str_starts_with($key, 'own:');

        $module = Module::query()
            ->where('template_id', $form->template_id)
            ->where('key', Str::after($key, 'own:'))
            ->when($isOwn, fn ($query) => $query->where('owner_id', $form->owner_id), fn ($query) => $query->whereNull('owner_id'))
            ->firstOrFail();

        return ['module' => $module->id, 'included' => ! str_starts_with($named, '!')];
    }, $modules);

    return app(SetFormModules::class)->handle($by ?? asSystem(), $form, $selections);
}

/** The owner's own module of the form's template, with its selection at the end of the form. */
function ownModuleOf(Form $form, string $key): Module
{
    $module = Module::factory()->ownedBy($form->owner_id)->create(['template_id' => $form->template_id, 'key' => $key, 'label' => $key]);

    FormModule::factory()->create([
        'form_id' => $form->id,
        'module_id' => $module->id,
        'position' => (int) FormModule::query()->where('form_id', $form->id)->max('position') + 1,
    ]);

    return $module;
}

/** Expects the refusal, and that it wrote and marked nothing. */
function expectFormModulesRefused(Closure $call, string $reason): void
{
    $before = ownerRows();

    try {
        $call();
        $refusal = null;
    } catch (OwnerContentRefused $refused) {
        $refusal = $refused->reason();
    }

    expect($refusal)->toBe($reason)
        ->and(ownerRows())->toBe($before);
}

beforeEach(function () {
    $this->template = templateWithModules(['household', '?crops', 'closing']);
    $this->team = Team::factory()->create();
    $this->form = formOf($this->template, $this->team);
});

it('is guarded as a change to the owner\'s forms', function () {
    expectGuarded(fn (Actor $by) => setFormModules($this->form, ['closing', 'crops', 'household'], $by), Ability::FormsManage, $this->form);

    expect(selectionsOf($this->form))->toBe(['closing', 'crops', 'household']);
});

it('reorders the modules', function () {
    $returned = setFormModules($this->form, ['closing', 'household', 'crops']);

    expect($returned->is($this->form))->toBeTrue()
        ->and(selectionsOf($this->form))->toBe(['closing', 'household', 'crops'])
        ->and(DB::table('odk_form_modules')->where('form_id', $this->form->id)->orderBy('position')->pluck('position')->all())->toBe([1, 2, 3]);
});

it('takes an optional module in and leaves it out again', function () {
    expect(selectionsOf($this->form))->toBe(['household', '!crops', 'closing']);

    setFormModules($this->form, ['household', 'crops', 'closing']);

    expect(selectionsOf($this->form))->toBe(['household', 'crops', 'closing']);

    setFormModules($this->form, ['household', '!crops', 'closing']);

    expect(selectionsOf($this->form))->toBe(['household', '!crops', 'closing']);
});

it('orders the owner\'s own module among the template\'s, and leaves it out', function () {
    ownModuleOf($this->form, 'extra');

    setFormModules($this->form, ['household', 'own:extra', 'crops', 'closing']);

    expect(selectionsOf($this->form))->toBe(['household', 'own:extra', 'crops', 'closing']);

    setFormModules($this->form, ['household', '!own:extra', 'crops', 'closing']);

    expect(selectionsOf($this->form))->toBe(['household', '!own:extra', 'crops', 'closing']);
});

it('refuses to leave a mandatory template module out', function () {
    expectFormModulesRefused(fn () => setFormModules($this->form, ['crops', 'household', '!closing']), OwnerContentRefused::MODULE_MANDATORY);
});

it('refuses a list that is not the whole form', function (array $modules) {
    expectFormModulesRefused(fn () => setFormModules($this->form, $modules), OwnerContentRefused::SELECTION_INCOMPLETE);
})->with([
    'a module is missing' => [['closing', 'household']],
    'a module is named twice' => [['household', 'crops', 'closing', 'crops']],
    'no module is named' => [[]],
]);

it('refuses a module the form has no selection for', function (string $whose) {
    $unknown = match ($whose) {
        'another template' => baseModule(templateWithModules(['elsewhere']), 'elsewhere'),
        'another owner' => ownModuleOf(formOf($this->template), 'theirs'),
        'the template, added since' => addTemplateModule($this->template, 'livestock', 4),
    };

    expectFormModulesRefused(
        fn () => setFormModules($this->form, ['household', 'crops', 'closing', ['module' => $unknown->id, 'included' => true]]),
        OwnerContentRefused::SELECTION_UNKNOWN_MODULE,
    );
})->with(['another template', 'another owner', 'the template, added since']);

it('never adds a selection', function () {
    addTemplateModule($this->template, 'livestock', 2);

    setFormModules($this->form, ['closing', 'crops', 'household']);

    expect(selectionsOf($this->form))->toBe(['closing', 'crops', 'household']);
});

it('keeps a retired module after the module it followed, without it being named', function () {
    baseModule($this->template, 'crops')->forceFill(['retired_at' => now()])->save();

    setFormModules($this->form, ['closing', 'household']);

    expect(selectionsOf($this->form))->toBe(['closing', 'household', '!crops']);
});

it('keeps a retired module first when it followed no other', function () {
    baseModule($this->template, 'household')->forceFill(['retired_at' => now()])->save();

    setFormModules($this->form, ['closing', 'crops']);

    expect(selectionsOf($this->form))->toBe(['household', 'closing', 'crops']);
});

it('refuses a retired module that is named', function () {
    baseModule($this->template, 'crops')->forceFill(['retired_at' => now()])->save();

    expectFormModulesRefused(fn () => setFormModules($this->form, ['household', 'crops', 'closing']), OwnerContentRefused::SELECTION_UNKNOWN_MODULE);
});

it('writes nothing and marks nothing for the selection the form already has', function () {
    setFormModules($this->form, ['closing', '!crops', 'household']);
    clearStale($this->form);
    $this->travel(1)->hours();
    $before = ownerRows();

    setFormModules($this->form, ['closing', '!crops', 'household']);

    expect(ownerRows())->toBe($before);
});

it('marks this form as possibly out of date, and no other form of the template', function () {
    $other = formOf($this->template);

    setFormModules($this->form, ['household', 'crops', 'closing']);

    expect(staleReasons($this->form, $other))->toBe([$this->form->id => MarkFormsStale::MODULE_SELECTION, $other->id => null])
        ->and(selectionsOf($other))->toBe(['household', '!crops', 'closing']);
});
