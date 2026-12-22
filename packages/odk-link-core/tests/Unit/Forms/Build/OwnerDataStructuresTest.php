<?php

/*
 * C6 design, section 3.8 (A8, L90): the data structures an owner's own additions need are made when its
 * form is built, and nothing is ever removed there.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Actions\AddOwnerQuestion;
use Stats4sd\OdkLink\Core\Actions\CreateOwnerModule;
use Stats4sd\OdkLink\Core\Actions\DeleteOwnerQuestion;
use Stats4sd\OdkLink\Core\Actions\ReplaceModule;
use Stats4sd\OdkLink\Core\Actions\SetDataMapping;
use Stats4sd\OdkLink\Core\Actions\SetModuleSettings;
use Stats4sd\OdkLink\Core\Forms\Build\OwnerDataStructures;
use Stats4sd\OdkLink\Core\Forms\ModuleContent;
use Stats4sd\OdkLink\Core\Forms\ModuleRow;
use Stats4sd\OdkLink\Core\Models\DataMapping;
use Stats4sd\OdkLink\Core\Models\DataTable;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\Variable;

beforeEach(fn () => prepareImports());

/** @param  array<string, string>  $columns */
function structureQuestion(string $name, string $type = 'text', array $columns = []): ModuleRow
{
    return new ModuleRow($name, $type, $columns, texts: ['label' => ['en' => ucfirst($name), 'fr' => ucfirst($name), 'fr-SN' => ucfirst($name)]]);
}

/** Gives the form a replacement of the template's `closing` module that holds a repeat of the owner's own. */
function formWithOwnRepeat(Form $form, Template $template, string $repeat = 'visit_rep'): void
{
    $module = app(SetModuleSettings::class)->handle(asSystem(), baseModule($template, 'closing'), false, true);

    app(ReplaceModule::class)->handle(asSystem(), $form, $module, new ModuleContent([
        structureQuestion($repeat, 'begin repeat'),
        structureQuestion('visitor'),
        structureQuestion('visits', 'integer'),
        new ModuleRow('', 'end repeat'),
    ]));
}

/** Adds a question of the owner's own to a new module of its own, at the top level of the form. */
function formWithOwnQuestion(Form $form, string $name = 'team_code', string $type = 'text'): SurveyRow
{
    $module = app(CreateOwnerModule::class)->handle(asSystem(), $form, "module_{$name}", 'Team questions');

    return app(AddOwnerQuestion::class)->handle(asSystem(), $form, ModuleVariant::query()->where('module_id', $module->id)->sole(), structureQuestion($name, $type));
}

function ensureStructures(Form $form): bool
{
    return DB::transaction(fn (): bool => app(OwnerDataStructures::class)->ensure($form, resolveForm($form)));
}

/** @return array<string, list<array<string, mixed>>> The three tables the build may write to, exactly as stored. */
function dataStructures(): array
{
    return contentSnapshot(['odk_data_tables', 'odk_data_mappings', 'odk_variables']);
}

it('gives an owner\'s repeat its own table and mapping', function () {
    [$form, $template, $team] = buildableForm();
    $other = formOf($template);
    formWithOwnRepeat($form, $template);

    expect(resolveForm($form)->mappings['/visit_rep']->dataTableId)->toBeNull()
        ->and(ensureStructures($form))->toBeTrue();

    $table = DataTable::query()->where('owner_id', $team->id)->sole();
    $mapping = DataMapping::query()->where('owner_id', $team->id)->sole();
    $resolved = resolveForm($form)->mappings['/visit_rep'];

    expect($table->only(['name', 'label']))->toBe(['name' => 'synthetic_household_survey_visit_rep', 'label' => 'Visit_rep'])
        ->and($mapping->only(['template_id', 'path', 'data_table_id', 'is_override']))->toBe(['template_id' => $template->id, 'path' => '/visit_rep', 'data_table_id' => $table->id, 'is_override' => false])
        ->and(Variable::query()->where('data_table_id', $table->id)->orderBy('position')->get()->map->only(['owner_id', 'name', 'type', 'label', 'position'])->all())->toBe([
            ['owner_id' => $team->id, 'name' => 'visitor', 'type' => 'text', 'label' => 'Visitor', 'position' => 1],
            ['owner_id' => $team->id, 'name' => 'visits', 'type' => 'integer', 'label' => 'Visits', 'position' => 2],
        ])
        ->and([$resolved->dataTableId, $resolved->origin, $resolved->ownerRepeat])->toBe([$table->id, 'owner', true])
        ->and(array_filter($resolved->variables, fn ($variable): bool => $variable->variableId === null))->toBe([])
        ->and(validateForm($form)->passes())->toBeTrue()
        // The other team's form of the template has no such repeat and gets nothing.
        ->and(array_keys(resolveForm($other)->mappings))->not->toContain('/visit_rep');
});

it('gives the table of a second repeat of that name a numeric suffix', function () {
    [$form, $template, $team] = buildableForm();
    DataTable::factory()->ownedBy($team)->create(['name' => 'synthetic_household_survey_visit_rep']);
    formWithOwnRepeat($form, $template);

    ensureStructures($form);

    expect(DataTable::query()->where('owner_id', $team->id)->orderBy('id')->pluck('name')->all())->toBe(['synthetic_household_survey_visit_rep', 'synthetic_household_survey_visit_rep_2']);
});

it('gives an owner\'s question an owner variable in the table it lands in', function () {
    [$form, $template, $team] = buildableForm();
    $rootTable = resolveForm($form)->mappings['']->dataTableId;
    $last = (int) Variable::query()->where('data_table_id', $rootTable)->max('position');
    formWithOwnQuestion($form, 'team_code');

    expect(ensureStructures($form))->toBeTrue();

    $variable = Variable::query()->where('name', 'team_code')->sole();

    expect($variable->only(['data_table_id', 'owner_id', 'type', 'label', 'position', 'retired_at']))->toBe([
        'data_table_id' => $rootTable, 'owner_id' => $team->id, 'type' => 'text', 'label' => 'Team_code', 'position' => $last + 1, 'retired_at' => null,
    ])
        ->and(collect(resolveForm($form)->mappings['']->variables)->firstWhere('name', 'team_code')->variableId)->toBe($variable->id)
        ->and(collect(resolveForm(formOf($template))->mappings['']->variables)->firstWhere('name', 'team_code'))->toBeNull();
});

it('gives a template question a shared variable in a table the template was pointed at', function () {
    [$form, $template] = buildableForm();
    $table = DataTable::factory()->create();
    app(SetDataMapping::class)->handle(asSystem(), $template, '/asset_rep', $table);

    expect(Variable::query()->where('data_table_id', $table->id)->count())->toBe(0)
        ->and(ensureStructures($form))->toBeTrue()
        ->and(Variable::query()->where('data_table_id', $table->id)->orderBy('position')->get()->map->only(['owner_id', 'name', 'type'])->all())->toBe([
            ['owner_id' => null, 'name' => 'asset_name', 'type' => 'text'],
            ['owner_id' => null, 'name' => 'asset_count', 'type' => 'integer'],
        ]);
});

it('brings back a retired variable of the same name and type, and never makes a second one', function () {
    [$form] = buildableForm();
    $variable = Variable::query()->where('name', 'hh_size')->sole();
    $variable->forceFill(['retired_at' => now()])->save();
    $count = Variable::query()->count();

    expect(ensureStructures($form))->toBeTrue()
        ->and($variable->refresh()->retired_at)->toBeNull()
        ->and(Variable::query()->count())->toBe($count);
});

it('leaves a retired variable of another type to the validator', function () {
    [$form] = buildableForm();
    $variable = Variable::query()->where('name', 'hh_size')->sole();
    $variable->forceFill(['retired_at' => now(), 'type' => 'text'])->save();

    expect(ensureStructures($form))->toBeFalse()
        ->and($variable->refresh()->retired_at)->not->toBeNull()
        ->and(validateForm($form)->codes())->toBe(['variable_type_conflict']);
});

it('removes and retires nothing when a question leaves', function () {
    [$form] = buildableForm();
    $question = formWithOwnQuestion($form, 'team_code');
    ensureStructures($form);
    $before = dataStructures();

    app(DeleteOwnerQuestion::class)->handle(asSystem(), $form, $question);

    expect(ensureStructures($form))->toBeFalse()
        ->and(dataStructures())->toBe($before);
});

it('writes nothing the second time, and nothing for a form with nothing of its own', function () {
    [$form, $template] = buildableForm();
    $plain = dataStructures();

    expect(ensureStructures($form))->toBeFalse()
        ->and(dataStructures())->toBe($plain);

    formWithOwnRepeat($form, $template);
    formWithOwnQuestion($form);

    expect(ensureStructures($form))->toBeTrue();
    $after = dataStructures();

    expect(ensureStructures($form))->toBeFalse()
        ->and(dataStructures())->toBe($after)
        ->and(staleReasons($form)[$form->id])->not->toBeNull();
});

it('makes nothing for a path of the template that has no table', function () {
    [$form, $template] = buildableForm();
    DB::table('odk_data_mappings')->where('template_id', $template->id)->where('path', '/asset_rep')->delete();
    $before = dataStructures();

    expect(ensureStructures($form))->toBeFalse()
        ->and(dataStructures())->toBe($before)
        ->and(validateForm($form)->codes())->toBe(['mapping_missing']);
});

it('makes one shared variable for two forms of a template', function () {
    [$form, $template] = buildableForm();
    $other = formOf($template);
    $table = DataTable::factory()->create();
    app(SetDataMapping::class)->handle(asSystem(), $template, '/asset_rep', $table);
    // What the second form resolved before the first one's build made the variables.
    $resolvedBefore = resolveForm($other);

    ensureStructures($form);
    $second = DB::transaction(fn (): bool => app(OwnerDataStructures::class)->ensure($other, $resolvedBefore));
    $completed = DB::transaction(fn () => app(OwnerDataStructures::class)->withCommittedVariables($other, $resolvedBefore));

    expect($second)->toBeFalse()
        ->and(Variable::query()->where('data_table_id', $table->id)->orderBy('id')->pluck('name')->all())->toBe(['asset_name', 'asset_count'])
        ->and(array_column($resolvedBefore->mappings['/asset_rep']->variables, 'variableId'))->toBe([null, null])
        ->and(array_column($completed->mappings['/asset_rep']->variables, 'variableId'))->toBe(Variable::query()->where('data_table_id', $table->id)->orderBy('id')->pluck('id')->all())
        ->and($completed->rows)->toBe($resolvedBefore->rows);
});
