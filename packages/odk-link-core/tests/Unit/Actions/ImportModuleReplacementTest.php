<?php

/*
 * C4 design, section 7 (L21, L25, L66): an owner's replacement of a template module is taken from an
 * uploaded workbook, checked by the rules of a template workbook. A list the template lacks becomes the
 * owner's own; for a list the template has, the template's choices stand.
 */

use Illuminate\Support\Facades\Event;
use Stats4sd\OdkLink\Core\Actions\ImportModuleReplacement;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\ManagedBy;
use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Events\ModuleReplacementChanged;
use Stats4sd\OdkLink\Core\Exceptions\InvalidModuleWorkbook;
use Stats4sd\OdkLink\Core\Exceptions\InvalidWorkbookUpload;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedChoice;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedModule;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedRow;
use Stats4sd\OdkLink\Core\Forms\ModuleContentStore;
use Stats4sd\OdkLink\Core\Forms\ProblemCode;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookIssue;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

function importReplacement(Form $form, Module $module, string $path, string $originalName = 'module.xlsx', ?ManagedBy $managedBy = null, ?Actor $by = null): ModuleVariant
{
    $arguments = [$by ?? asSystem(), $form, $module, workbookUpload($path, $originalName)];

    return app(ImportModuleReplacement::class)->handle(...$arguments, ...($managedBy === null ? [] : [$managedBy]));
}

/**
 * A valid workbook with these survey rows, the two lists `yn` and `region`, and the settings of the small
 * workbook. `region` is a list `template-v1.xlsx` has, with other choices; `yn` is one it lacks.
 *
 * @param  list<array<string, mixed>>  $survey
 */
function importReplacementWorkbook(array $survey): string
{
    return WorkbookBuilder::small()
        ->survey($survey)
        ->choices([
            ['list_name' => 'yn', 'name' => 'yes', 'label::English (en)' => 'Yes', 'label::French (fr)' => 'Oui'],
            ['list_name' => 'yn', 'name' => 'no', 'label::English (en)' => 'No', 'label::French (fr)' => 'Non'],
            ['list_name' => 'region', 'name' => 'east', 'label::English (en)' => 'East', 'label::French (fr)' => 'Est'],
            ['list_name' => 'region', 'name' => 'west', 'label::English (en)' => 'West', 'label::French (fr)' => 'Ouest'],
        ])
        ->path();
}

/** A survey row of the workbook above, labelled in English and French. */
function importReplacementRow(string $module, string $name, string $type = 'text'): array
{
    return ['module' => $module, 'type' => $type, 'name' => $name, 'label::English (en)' => ucfirst($name), 'label::French (fr)' => ucfirst($name) . ' (fr)'];
}

/** @return list<string> The names of the form's rows of one module, in order. */
function importReplacementNames(Form $form, string $moduleKey): array
{
    return array_map(fn (ResolvedRow $row): string => $row->name, resolveForm($form)->rowsOf($moduleKey));
}

beforeEach(function () {
    prepareImports();

    $this->template = importedTemplate();
    $this->closing = baseModule($this->template, 'closing');
    $this->closing->update(['is_replaceable' => true]);

    $this->team = Team::factory()->create();
    $this->otherTeam = Team::factory()->create();
    $this->form = formOf($this->template, $this->team);
    $this->otherForm = formOf($this->template, $this->otherTeam);
});

it('is guarded as a change to the form', function () {
    $path = WorkbookBuilder::small()->path();

    expectGuarded(fn (Actor $by) => importReplacement($this->form, $this->closing, $path, by: $by), Ability::FormsManage, $this->form);

    expect(importReplacementNames($this->form, 'closing'))->toBe(['full_name', 'age', 'consent']);
});

it('refuses a module that is not this owner\'s under this template, and writes nothing', function (string $whose) {
    $theirs = $whose === 'another template'
        ? tap(addTemplateModule(templateWithModules(['household']), 'closing', 2), fn (Module $module) => $module->update(['is_replaceable' => true]))
        : Module::factory()->ownedBy($this->otherTeam)->create(['template_id' => $this->template->id, 'key' => 'theirs']);
    $before = ownerRows();

    expect(fn () => importReplacement($this->form, $theirs, WorkbookBuilder::small()->path()))->toThrow(OwnerMismatch::class)
        ->and(ownerRows())->toBe($before);
})->with(['another template', 'another owner']);

it('refuses a file that is not an acceptable upload before reading it', function (Closure $upload, string $reason) {
    [$path, $name] = $upload();
    $before = ownerRows();

    expect(fn () => importReplacement($this->form, $this->closing, $path, $name))
        ->toThrow(fn (InvalidWorkbookUpload $refused) => expect($refused->reason())->toBe($reason))
        ->and(ownerRows())->toBe($before);
})->with([
    'no file' => [fn () => ['/nowhere/module.xlsx', 'module.xlsx'], InvalidWorkbookUpload::MISSING],
    'not named .xlsx' => [fn () => [WorkbookBuilder::small()->path(), 'module.csv'], InvalidWorkbookUpload::NOT_XLSX],
    'an empty file' => [fn () => [tap(WorkbookBuilder::temporaryPath(), fn (string $path) => touch($path)), 'module.xlsx'], InvalidWorkbookUpload::EMPTY],
]);

it('refuses a workbook with errors, carrying its issues, and writes nothing', function (string $workbook, string $code) {
    Event::fake([ModuleReplacementChanged::class]);
    $before = ownerRows();
    $thrown = null;

    try {
        importReplacement($this->form, $this->closing, workbookPath($workbook));
    } catch (InvalidModuleWorkbook $invalid) {
        $thrown = $invalid;
    }

    expect($thrown)->toBeInstanceOf(InvalidModuleWorkbook::class)
        ->and($thrown->issues)->each->toBeInstanceOf(WorkbookIssue::class)
        ->and(array_map(fn (WorkbookIssue $issue): string => $issue->code, array_filter($thrown->issues, fn (WorkbookIssue $issue): bool => $issue->isError())))->toContain($code)
        ->and($thrown->getMessage())->not->toBe('')->not->toContain('odk-link::')
        ->and(ownerRows())->toBe($before);

    Event::assertNotDispatched(ModuleReplacementChanged::class);
})->with([
    ['malformed/duplicate-question-names.xlsx', 'duplicate_question_name'],
    ['malformed/missing-choice-list.xlsx', 'choice_list_missing'],
    ['malformed/unbalanced-group.xlsx', 'unclosed_begin'],
]);

it('carries the warnings of the workbook with its errors', function () {
    $path = WorkbookBuilder::small()
        ->survey([
            ['module' => 'people', 'type' => 'text', 'name' => 'twice', 'label::English (en)' => 'One'],
            ['module' => 'people', 'type' => 'text', 'name' => 'twice', 'label::English (en)' => 'Two'],
        ])
        ->path();

    try {
        importReplacement($this->form, $this->closing, $path);
        $issues = [];
    } catch (InvalidModuleWorkbook $invalid) {
        $issues = $invalid->issues;
    }

    expect(array_filter($issues, fn (WorkbookIssue $issue): bool => $issue->isError()))->not->toBeEmpty()
        ->and(array_filter($issues, fn (WorkbookIssue $issue): bool => ! $issue->isError()))->not->toBeEmpty();
});

it('takes the rows of the workbook\'s module that has the target\'s key', function () {
    $path = importReplacementWorkbook([
        importReplacementRow('household', 'other_question'),
        importReplacementRow('closing', 'farewell'),
        importReplacementRow('closing', 'come_again', 'select_one yn'),
        importReplacementRow('extra', 'another_question'),
    ]);

    $variant = importReplacement($this->form, $this->closing, $path);

    expect(importReplacementNames($this->form, 'closing'))->toBe(['farewell', 'come_again'])
        ->and($variant->refresh()->content_hash)->toBe(parseWorkbook($path)->module('closing')->contentHash)
        ->and(importReplacementNames($this->form, 'household'))->toBe(importReplacementNames($this->otherForm, 'household'));
});

it('takes the rows of the workbook\'s only module, whatever its key', function () {
    $path = importReplacementWorkbook([
        importReplacementRow('anything', 'farewell'),
        importReplacementRow('anything', 'come_again', 'select_one yn'),
    ]);

    $variant = importReplacement($this->form, $this->closing, $path);

    expect(importReplacementNames($this->form, 'closing'))->toBe(['farewell', 'come_again'])
        ->and($variant->refresh()->content_hash)->toBe(parseWorkbook($path)->module('anything')->contentHash);
});

it('refuses a workbook of several modules with none of the target\'s key, and writes nothing', function () {
    $path = importReplacementWorkbook([
        importReplacementRow('first', 'farewell'),
        importReplacementRow('second', 'come_again', 'select_one yn'),
    ]);
    $before = ownerRows();
    $refused = null;

    try {
        importReplacement($this->form, $this->closing, $path);
    } catch (OwnerContentRefused $caught) {
        $refused = $caught;
    }

    expect($refused?->reason())->toBe(OwnerContentRefused::MODULE_NOT_IN_WORKBOOK)
        ->and($refused->params)->toBe(['module' => 'closing'])
        ->and(ownerRows())->toBe($before);
});

it('refuses a module the administrator has not made replaceable, and keeps none of the workbook\'s lists', function () {
    $fixed = baseModule($this->template, 'livelihoods');
    $before = ownerRows();
    $refused = null;

    try {
        importReplacement($this->form, $fixed, WorkbookBuilder::small()->path());
    } catch (OwnerContentRefused $caught) {
        $refused = $caught;
    }

    expect($refused?->reason())->toBe(OwnerContentRefused::MODULE_NOT_REPLACEABLE)
        ->and(ownerRows())->toBe($before)
        ->and(ChoiceList::query()->whereNotNull('owner_id')->count())->toBe(0);
});

it('makes a list the template lacks the owner\'s own, with the workbook\'s choices and labels', function () {
    $variant = importReplacement($this->form, $this->closing, importReplacementWorkbook([
        importReplacementRow('closing', 'come_again', 'select_one yn'),
    ]));

    $list = ChoiceList::query()->where('list_name', 'yn')->sole();
    $choices = Choice::query()->where('choice_list_id', $list->id)->orderBy('position')->get();
    $labels = Text::query()
        ->where('item_type', MorphAliases::aliasFor(Choice::class))
        ->whereIn('item_id', $choices->modelKeys())
        ->get();
    $resolved = resolveForm($this->form)->list('yn');

    expect($list->only(['template_id', 'owner_id']))->toBe(['template_id' => $this->template->id, 'owner_id' => $this->team->id])
        ->and($choices->pluck('name')->all())->toBe(['yes', 'no'])
        ->and($choices->pluck('owner_id')->unique()->all())->toBe([$this->team->id])
        ->and($labels->pluck('owner_id')->unique()->all())->toBe([$this->team->id])
        ->and($labels->map(fn (Text $text): string => "{$text->field->value}|{$text->text}")->sort()->values()->all())->toBe(['label|No', 'label|Non', 'label|Oui', 'label|Yes'])
        ->and(SurveyRow::query()->where('module_variant_id', $variant->id)->where('name', 'come_again')->value('choice_list_id'))->toBe($list->id)
        ->and($resolved->ownedByOwner)->toBeTrue()
        ->and(resolvedChoices($this->form, 'yn'))->toBe(['yes', 'no'])
        ->and(array_map(fn (ResolvedChoice $choice): ?string => $choice->text(TextField::Label, 'fr')?->text, $resolved->choices))->toBe(['Oui', 'Non'])
        ->and(resolveForm($this->otherForm)->list('yn'))->toBeNull()
        ->and(validateForm($this->form)->codes())->not->toContain(ProblemCode::ChoiceListMissing->value)->not->toContain(ProblemCode::ChoiceListEmpty->value);
});

it('keeps the template\'s choices for a list the template has, and ignores the workbook\'s', function () {
    $variant = importReplacement($this->form, $this->closing, importReplacementWorkbook([
        importReplacementRow('closing', 'next_region', 'select_one region'),
    ]));

    $region = baseList($this->template, 'region');

    expect(ChoiceList::query()->whereNotNull('owner_id')->count())->toBe(0)
        ->and(Choice::query()->whereNotNull('owner_id')->count())->toBe(0)
        ->and(Choice::query()->where('choice_list_id', $region->id)->orderBy('position')->pluck('name')->all())->toBe(['north', 'south'])
        ->and(SurveyRow::query()->where('module_variant_id', $variant->id)->where('name', 'next_region')->value('choice_list_id'))->toBe($region->id)
        ->and(resolvedChoices($this->form, 'region'))->toBe(['north', 'south'])
        ->and(resolvedChoices($this->otherForm, 'region'))->toBe(['north', 'south']);
});

it('keeps the owner\'s list of that name as it is when the owner already has one', function () {
    $path = importReplacementWorkbook([importReplacementRow('closing', 'come_again', 'select_one yn')]);
    importReplacement($this->form, $this->closing, $path);
    $list = ChoiceList::query()->where('list_name', 'yn')->sole();
    Choice::query()->where('choice_list_id', $list->id)->where('name', 'no')->sole()->update(['name' => 'never']);

    importReplacement($this->form, $this->closing, importReplacementWorkbook([
        importReplacementRow('closing', 'come_back', 'select_one yn'),
    ]));

    expect(ChoiceList::query()->where('list_name', 'yn')->pluck('id')->all())->toBe([$list->id])
        ->and(resolvedChoices($this->form, 'yn'))->toBe(['yes', 'never'])
        ->and(importReplacementNames($this->form, 'closing'))->toBe(['come_back']);
});

it('gives each owner its own list from the same workbook', function () {
    $path = importReplacementWorkbook([importReplacementRow('closing', 'come_again', 'select_one yn')]);

    importReplacement($this->form, $this->closing, $path);
    importReplacement($this->otherForm, $this->closing, $path);

    expect(ChoiceList::query()->where('list_name', 'yn')->orderBy('owner_id')->pluck('owner_id')->all())->toBe([$this->team->id, $this->otherTeam->id])
        ->and(resolvedChoices($this->form, 'yn'))->toBe(['yes', 'no'])
        ->and(resolvedChoices($this->otherForm, 'yn'))->toBe(['yes', 'no']);
});

it('makes a replacement the host manages, in this owner\'s form only, and announces it', function () {
    Event::fake([ModuleReplacementChanged::class]);
    $path = importReplacementWorkbook([
        ['module' => 'closing', 'type' => 'begin_group', 'name' => 'bye', 'label::English (en)' => 'Goodbye', 'label::French (fr)' => 'Au revoir'],
        [...importReplacementRow('closing', 'farewell'), 'required' => 'yes', 'hint::English (en)' => 'A last word'],
        ['module' => 'closing', 'type' => 'end_group'],
    ]);

    $variant = importReplacement($this->form, $this->closing, $path)->refresh();

    $module = resolveForm($this->form)->module('closing');
    $farewell = resolveForm($this->form)->row('farewell');

    expect($variant->only(['module_id', 'owner_id']))->toBe(['module_id' => $this->closing->id, 'owner_id' => $this->team->id])
        ->and($variant->managed_by)->toBe(ManagedBy::Host)
        ->and($variant->base_content_hash)->toBe(ModuleVariant::query()->where('module_id', $this->closing->id)->whereNull('owner_id')->value('content_hash'))
        ->and($variant->content_hash)->toBe(parseWorkbook($path)->module('closing')->contentHash)
        ->and(app(ModuleContentStore::class)->read($variant)->hash())->toBe($variant->content_hash)
        ->and([$module->source, $module->variantId, $module->managedBy, $module->baseChanged])->toBe([ResolvedModule::REPLACEMENT, $variant->id, ManagedBy::Host, false])
        ->and(resolvedModules($this->form))->toBe(['household', 'crops', 'livelihoods', 'closing (replacement)'])
        ->and(importReplacementNames($this->form, 'closing'))->toBe(['bye', 'farewell', '__end:bye'])
        ->and([$farewell->path, $farewell->columns['required']])->toBe(['/bye', 'yes'])
        ->and(resolvedText($this->form, 'farewell', 'fr'))->toBe('Farewell (fr)')
        ->and(resolvedText($this->form, 'farewell', 'en', TextField::Hint))->toBe('A last word')
        ->and(resolvedModules($this->otherForm))->toBe(['household', 'crops', 'livelihoods', 'closing'])
        ->and(staleReasons($this->form, $this->otherForm))->toBe([$this->form->id => MarkFormsStale::MODULE_REPLACEMENT, $this->otherForm->id => null]);

    Event::assertDispatchedTimes(ModuleReplacementChanged::class, 1);
    Event::assertDispatched(fn (ModuleReplacementChanged $event): bool => [$event->formId, $event->moduleId, $event->ownerId, $event->change] === [$this->form->id, $this->closing->id, $this->team->id, 'created']);
});

it('can make a replacement the team manages', function () {
    $variant = importReplacement($this->form, $this->closing, WorkbookBuilder::small()->path(), managedBy: ManagedBy::Team);

    expect($variant->refresh()->managed_by)->toBe(ManagedBy::Team);
});

it('announces a second workbook with other content as a change', function () {
    importReplacement($this->form, $this->closing, importReplacementWorkbook([importReplacementRow('closing', 'farewell')]));
    Event::fake([ModuleReplacementChanged::class]);

    importReplacement($this->form, $this->closing, importReplacementWorkbook([importReplacementRow('closing', 'farewell'), importReplacementRow('closing', 'postscript')]));

    expect(importReplacementNames($this->form, 'closing'))->toBe(['farewell', 'postscript']);

    Event::assertDispatchedTimes(ModuleReplacementChanged::class, 1);
    Event::assertDispatched(fn (ModuleReplacementChanged $event): bool => $event->change === 'changed');
});

it('writes nothing, marks nothing and announces nothing for the same workbook again', function () {
    $survey = [
        ['module' => 'closing', 'type' => 'begin_group', 'name' => 'bye', 'label::English (en)' => 'Goodbye'],
        importReplacementRow('closing', 'come_again', 'select_one yn'),
        importReplacementRow('closing', 'next_region', 'select_one region'),
        ['module' => 'closing', 'type' => 'end_group'],
    ];
    importReplacement($this->form, $this->closing, importReplacementWorkbook($survey));
    clearStale($this->form);
    $this->travel(1)->hours();
    Event::fake([ModuleReplacementChanged::class]);
    $before = ownerRows();

    importReplacement($this->form, $this->closing, importReplacementWorkbook($survey));

    expect(ownerRows())->toBe($before);

    Event::assertNotDispatched(ModuleReplacementChanged::class);
});
