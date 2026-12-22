<?php

/*
 * C4 design, section 7 (L50, L66, L78): an owner adds modules of its own to its form, renames them and
 * removes them, in its own form only.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Actions\AddOwnerQuestion;
use Stats4sd\OdkLink\Core\Actions\CreateOwnerModule;
use Stats4sd\OdkLink\Core\Actions\DeleteOwnerModule;
use Stats4sd\OdkLink\Core\Actions\UpdateOwnerModule;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\ManagedBy;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Forms\ModuleContent;
use Stats4sd\OdkLink\Core\Forms\ModuleRow;
use Stats4sd\OdkLink\Core\Forms\ProblemCode;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormModule;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

function createOwnModule(Form $form, string $key, string $label = 'Extra questions', ?Module $after = null, ?Actor $by = null, ManagedBy $managedBy = ManagedBy::Team): Module
{
    return app(CreateOwnerModule::class)->handle($by ?? asSystem(), $form, $key, $label, $after, $managedBy);
}

function updateOwnModule(Form $form, Module $module, string $label, ?Actor $by = null): Module
{
    return app(UpdateOwnerModule::class)->handle($by ?? asSystem(), $form, $module, $label);
}

function deleteOwnModule(Form $form, Module $module, ?Actor $by = null): void
{
    app(DeleteOwnerModule::class)->handle($by ?? asSystem(), $form, $module);
}

/** A labelled text question in the owner's module, added as the owner's users add it. */
function ownModuleQuestion(Form $form, Module $module, string $name): SurveyRow
{
    return app(AddOwnerQuestion::class)->handle(
        asSystem(),
        $form,
        ModuleVariant::query()->where('module_id', $module->id)->sole(),
        new ModuleRow($name, 'text', texts: ['label' => ['en' => "Label of {$name}", 'fr' => "Libellé de {$name}"]]),
    );
}

/** Expects the refusal, and that it wrote and marked nothing. */
function expectOwnModuleRefused(Closure $call, string $reason): void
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
    prepareImports();

    $this->template = importedTemplate();
    $this->team = Team::factory()->create();
    $this->otherTeam = Team::factory()->create();
    $this->form = formOf($this->template, $this->team);
    $this->otherForm = formOf($this->template, $this->otherTeam);
});

describe('every own module action', function () {
    it('is guarded as a change to the form', function (string $action) {
        $existing = createOwnModule($this->form, 'existing', 'Existing');

        $call = match ($action) {
            'create' => fn (Actor $by) => createOwnModule($this->form, 'extra', by: $by),
            'update' => fn (Actor $by) => updateOwnModule($this->form, $existing, 'Renamed', $by),
            'delete' => fn (Actor $by) => deleteOwnModule($this->form, $existing, $by),
        };

        expectGuarded($call, Ability::FormsManage, $this->form);

        expect(Module::query()->where('owner_id', $this->team->id)->orderBy('id')->pluck('label', 'key')->all())->toBe(match ($action) {
            'create' => ['existing' => 'Existing', 'extra' => 'Extra questions'],
            'update' => ['existing' => 'Renamed'],
            'delete' => [],
        });
    })->with(['create', 'update', 'delete']);

    it('refuses a module of another owner or of another template', function (string $action, string $whose) {
        $theirs = $whose === 'another owner'
            ? createOwnModule($this->otherForm, 'theirs')
            : createOwnModule(formOf(templateWithModules(['household']), $this->team), 'theirs');
        clearStale($this->form, $this->otherForm);
        $before = ownerRows();

        $call = match ($action) {
            'create after' => fn () => createOwnModule($this->form, 'extra', after: $theirs),
            'update' => fn () => updateOwnModule($this->form, $theirs, 'Renamed'),
            'delete' => fn () => deleteOwnModule($this->form, $theirs),
        };

        expect($call)->toThrow(OwnerMismatch::class)
            ->and(ownerRows())->toBe($before);
    })->with(['create after', 'update', 'delete'])->with(['another owner', 'another template']);
});

describe('CreateOwnerModule', function () {
    it('makes an optional module of the owner with content its users maintain and no question', function () {
        $module = createOwnModule($this->form, 'extra', 'Extra questions');

        $variant = ModuleVariant::query()->where('module_id', $module->id)->sole();

        expect($module->refresh()->only(['template_id', 'owner_id', 'key', 'label', 'is_optional', 'is_replaceable', 'retired_at']))->toBe([
            'template_id' => $this->template->id,
            'owner_id' => $this->team->id,
            'key' => 'extra',
            'label' => 'Extra questions',
            'is_optional' => true,
            'is_replaceable' => false,
            'retired_at' => null,
        ])
            ->and($variant->owner_id)->toBeNull()
            ->and($variant->managed_by)->toBe(ManagedBy::Team)
            ->and($variant->content_hash)->toBe((new ModuleContent([]))->hash())
            ->and(SurveyRow::query()->where('module_variant_id', $variant->id)->count())->toBe(0);
    });

    it('records that the host maintains the content when told so', function () {
        $module = createOwnModule($this->form, 'extra', managedBy: ManagedBy::Host);

        expect(ModuleVariant::query()->where('module_id', $module->id)->sole()->managed_by)->toBe(ManagedBy::Host);
    });

    it('includes the module last when no place is given, in this owner\'s form only', function () {
        createOwnModule($this->form, 'extra');
        createOwnModule($this->form, 'more');

        expect(selectionsOf($this->form))->toBe(['household', 'crops', 'livelihoods', 'closing', 'own:extra', 'own:more'])
            ->and(selectionsOf($this->otherForm))->toBe(['household', 'crops', 'livelihoods', 'closing']);
    });

    it('places the module after the given one and keeps the order of the others', function (string $afterKey, array $expected) {
        DB::table('odk_form_modules')->where('form_id', $this->form->id)->where('module_id', baseModule($this->template, 'livelihoods')->id)->update(['included' => false]);
        createOwnModule($this->form, 'first');

        $after = Module::query()->where('template_id', $this->template->id)->where('key', $afterKey)->sole();
        createOwnModule($this->form, 'extra', after: $after);

        expect(selectionsOf($this->form))->toBe($expected)
            ->and(FormModule::query()->where('form_id', $this->form->id)->orderBy('position')->pluck('position')->all())->toBe([1, 2, 3, 4, 5, 6])
            ->and(selectionsOf($this->otherForm))->toBe(['household', 'crops', 'livelihoods', 'closing']);
    })->with([
        'the first module' => ['household', ['household', 'own:extra', 'crops', '!livelihoods', 'closing', 'own:first']],
        'a module left out' => ['livelihoods', ['household', 'crops', '!livelihoods', 'own:extra', 'closing', 'own:first']],
        'the owner\'s own, last' => ['first', ['household', 'crops', '!livelihoods', 'closing', 'own:first', 'own:extra']],
    ]);

    it('resolves as the owner\'s own module, and validation warns that it is empty', function () {
        createOwnModule($this->form, 'extra', 'Extra questions', after: baseModule($this->template, 'household'));

        $resolved = resolveForm($this->form)->module('extra');
        $empty = validateForm($this->form)->of(ProblemCode::ModuleEmpty);

        expect(resolvedModules($this->form))->toBe(['household', 'extra (own)', 'crops', 'livelihoods', 'closing'])
            ->and(resolvedModules($this->otherForm))->toBe(['household', 'crops', 'livelihoods', 'closing'])
            ->and($resolved->label)->toBe('Extra questions')
            ->and($resolved->managedBy)->toBe(ManagedBy::Team)
            ->and($empty)->toHaveCount(1)
            ->and($empty[0]->params)->toBe(['module' => 'extra'])
            ->and($empty[0]->isBlocking())->toBeFalse();
    });

    it('stops warning once the module has a question', function () {
        $module = createOwnModule($this->form, 'extra');
        ownModuleQuestion($this->form, $module, 'extra_note');

        expect(validateForm($this->form)->of(ProblemCode::ModuleEmpty))->toBe([]);
    });

    it('marks this owner\'s form as a change of its modules, and no other form', function () {
        createOwnModule($this->form, 'extra');

        expect(staleReasons($this->form, $this->otherForm))->toBe([$this->form->id => MarkFormsStale::MODULE_SELECTION, $this->otherForm->id => null]);
    });

    it('refuses a key that is not a name ODK can use', function (string $key) {
        expectOwnModuleRefused(fn () => createOwnModule($this->form, $key), OwnerContentRefused::MODULE_KEY_INVALID);
    })->with([
        'empty' => [''],
        'starting with a digit' => ['1extra'],
        'white space' => ['has space'],
        'a trailing line break' => ["extra\n"],
        '101 characters' => [str_repeat('a', 101)],
    ]);

    it('accepts a key of 100 characters', function () {
        expect(createOwnModule($this->form, str_repeat('a', 100))->exists)->toBeTrue();
    });

    it('refuses the key of a live module of the template', function () {
        expectOwnModuleRefused(fn () => createOwnModule($this->form, 'crops'), OwnerContentRefused::MODULE_KEY_TAKEN);
    });

    it('refuses a key the owner already used', function () {
        createOwnModule($this->form, 'extra');
        clearStale($this->form);

        expectOwnModuleRefused(fn () => createOwnModule($this->form, 'extra'), OwnerContentRefused::MODULE_KEY_TAKEN);
    });

    it('accepts a key another owner used', function () {
        createOwnModule($this->otherForm, 'extra');

        createOwnModule($this->form, 'extra');

        expect(resolvedModules($this->form))->toBe(['household', 'crops', 'livelihoods', 'closing', 'extra (own)'])
            ->and(resolvedModules($this->otherForm))->toBe(['household', 'crops', 'livelihoods', 'closing', 'extra (own)'])
            ->and(Module::query()->where('template_id', $this->template->id)->where('key', 'extra')->orderBy('owner_id')->pluck('owner_id')->all())->toBe([$this->team->id, $this->otherTeam->id]);
    });

    it('accepts the key of a module that has left the template', function () {
        DB::table('odk_modules')->where('id', baseModule($this->template, 'closing')->id)->update(['retired_at' => now()]);

        createOwnModule($this->form, 'closing');

        expect(resolvedModules($this->form))->toBe(['household', 'crops', 'livelihoods', 'closing (own)']);
    });
});

describe('UpdateOwnerModule', function () {
    beforeEach(function () {
        $this->module = createOwnModule($this->form, 'extra', 'Extra questions');
        clearStale($this->form);
    });

    it('changes the label and marks this owner\'s form', function () {
        $returned = updateOwnModule($this->form, $this->module, 'Our questions');

        expect($returned->is($this->module))->toBeTrue()
            ->and($this->module->refresh()->only(['key', 'label']))->toBe(['key' => 'extra', 'label' => 'Our questions'])
            ->and(resolveForm($this->form)->module('extra')->label)->toBe('Our questions')
            ->and(staleReasons($this->form, $this->otherForm))->toBe([$this->form->id => MarkFormsStale::MODULE_SELECTION, $this->otherForm->id => null]);
    });

    it('writes nothing and marks nothing for the label it already has', function () {
        $this->travel(1)->hours();
        $before = ownerRows();

        updateOwnModule($this->form, $this->module, 'Extra questions');

        expect(ownerRows())->toBe($before);
    });

    it('refuses a module of the template', function () {
        expectOwnModuleRefused(fn () => updateOwnModule($this->form, baseModule($this->template, 'crops'), 'Our crops'), OwnerContentRefused::NOT_OWNER_MODULE);

        expect(baseModule($this->template, 'crops')->label)->not->toBe('Our crops');
    });
});

describe('DeleteOwnerModule', function () {
    it('removes the module with its questions, their text, its content and its place in the form', function () {
        $module = createOwnModule($this->form, 'extra', after: baseModule($this->template, 'household'));
        $question = ownModuleQuestion($this->form, $module, 'extra_note');
        ownModuleQuestion($this->form, $module, 'extra_more');
        $variant = ModuleVariant::query()->where('module_id', $module->id)->sole();
        clearStale($this->form);

        deleteOwnModule($this->form, $module);

        expect(Module::query()->whereKey($module->id)->exists())->toBeFalse()
            ->and(ModuleVariant::query()->whereKey($variant->id)->exists())->toBeFalse()
            ->and(SurveyRow::query()->where('module_variant_id', $variant->id)->count())->toBe(0)
            ->and(Text::query()->where('item_type', MorphAliases::aliasFor(SurveyRow::class))->where('item_id', $question->id)->count())->toBe(0)
            ->and(Text::query()->where('owner_id', $this->team->id)->count())->toBe(0)
            ->and(selectionsOf($this->form))->toBe(['household', 'crops', 'livelihoods', 'closing'])
            ->and(resolvedModules($this->form))->toBe(['household', 'crops', 'livelihoods', 'closing'])
            ->and(staleReasons($this->form))->toBe([$this->form->id => MarkFormsStale::MODULE_SELECTION]);
    });

    it('leaves another owner\'s module of the same key untouched', function () {
        $module = createOwnModule($this->form, 'extra');
        ownModuleQuestion($this->form, $module, 'extra_note');
        $theirs = createOwnModule($this->otherForm, 'extra');
        $theirQuestion = ownModuleQuestion($this->otherForm, $theirs, 'extra_note');
        clearStale($this->form, $this->otherForm);

        deleteOwnModule($this->form, $module);

        expect(resolvedModules($this->otherForm))->toBe(['household', 'crops', 'livelihoods', 'closing', 'extra (own)'])
            ->and(resolvedText($this->otherForm, 'extra_note', 'en'))->toBe('Label of extra_note')
            ->and(resolvedText($this->otherForm, 'extra_note', 'fr'))->toBe('Libellé de extra_note')
            ->and(SurveyRow::query()->whereKey($theirQuestion->id)->exists())->toBeTrue()
            ->and(staleReasons($this->otherForm))->toBe([$this->otherForm->id => null]);
    });

    it('removes a module that has no question', function () {
        $module = createOwnModule($this->form, 'extra');

        deleteOwnModule($this->form, $module);

        expect(ownerSelections()[$this->form->id])->toBe(['household', 'crops', 'livelihoods', 'closing'])
            ->and(Module::query()->where('owner_id', $this->team->id)->count())->toBe(0);
    });

    it('refuses a module of the template', function () {
        $crops = baseModule($this->template, 'crops');

        expectOwnModuleRefused(fn () => deleteOwnModule($this->form, $crops), OwnerContentRefused::NOT_OWNER_MODULE);

        expect(Module::query()->whereKey($crops->id)->exists())->toBeTrue()
            ->and(resolvedModules($this->form))->toBe(['household', 'crops', 'livelihoods', 'closing']);
    });
});
