<?php

/*
 * C4 design, section 7 (M1): an administrator sends the answers of a template's top level, or of one of
 * its repeats, to a data table of their choosing instead of the one the import made.
 */

use Stats4sd\OdkLink\Core\Actions\SetDataMapping;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedMapping;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedVariable;
use Stats4sd\OdkLink\Core\Models\DataMapping;
use Stats4sd\OdkLink\Core\Models\DataTable;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\Record;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\Variable;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

/** The tables a mapping change may write to, with the forms it marks. */
const MAPPING_TABLES = ['odk_data_mappings', 'odk_data_tables', 'odk_variables', 'odk_records', 'odk_forms'];

function mappingSet(Template $template, string $path, DataTable $table, ?Actor $by = null): DataMapping
{
    return app(SetDataMapping::class)->handle($by ?? asSystem(), $template, $path, $table);
}

/** The template's own mapping of the path. */
function mappingAt(Template $template, string $path): DataMapping
{
    return DataMapping::query()->where('template_id', $template->id)->whereNull('owner_id')->where('path', $path)->sole();
}

/** The table the template's own mapping of the path points to. */
function mappingTable(Template $template, string $path): DataTable
{
    return DataTable::query()->findOrFail(mappingAt($template, $path)->data_table_id);
}

/** @return list<string> The names of the variables stored in the table, sorted. */
function mappingVariables(DataTable $table): array
{
    return Variable::query()->where('data_table_id', $table->id)->orderBy('name')->pluck('name')->all();
}

/** Expects the refusal, and that no mapping, table or variable changed and no form was marked. */
function expectMappingRefused(Closure $call, string $reason): void
{
    $before = contentSnapshot(MAPPING_TABLES);

    try {
        $call();
        $refusal = null;
    } catch (OwnerContentRefused $refused) {
        $refusal = $refused->reason();
    }

    expect($refusal)->toBe($reason)
        ->and(contentSnapshot(MAPPING_TABLES))->toBe($before);
}

beforeEach(function () {
    prepareImports();

    $this->template = importedTemplate();
    $this->team = Team::factory()->create();
    $this->form = formOf($this->template, $this->team);
    $this->target = DataTable::factory()->shared()->create(['name' => 'all_crops']);
});

it('is guarded as a change to the template', function (string $whose) {
    $template = $whose === 'shared' ? $this->template : importedTemplate(attributes: ['owner_id' => $this->team->id]);

    expectGuarded(fn (Actor $by) => mappingSet($template, '/crop_rep', $this->target, $by), Ability::TemplatesManage, $template);

    expect(mappingAt($template, '/crop_rep')->data_table_id)->toBe($this->target->id);
})->with(['shared', 'private']);

describe('the path', function () {
    it('accepts the top level and every live repeat of the template', function (string $path) {
        $mapping = mappingSet($this->template, $path, $this->target);

        expect($mapping->only(['template_id', 'owner_id', 'path', 'data_table_id']))->toBe(['template_id' => $this->template->id, 'owner_id' => null, 'path' => $path, 'data_table_id' => $this->target->id]);
    })->with([
        'the top level' => [''],
        'a repeat' => ['/crop_rep'],
        'a nested repeat' => ['/crop_rep/plot_rep'],
        'a repeat of another module' => ['/asset_rep'],
    ]);

    it('refuses a path that is not a live repeat of the template', function (string $path) {
        expectMappingRefused(fn () => mappingSet($this->template, $path, $this->target), OwnerContentRefused::MAPPING_PATH_UNKNOWN);
    })->with([
        'no such row' => ['/nowhere'],
        'a group' => ['/hh_group'],
        'a question in a repeat' => ['/crop_rep/area'],
        'a nested repeat without its parent' => ['/plot_rep'],
        'a repeat without its leading slash' => ['crop_rep'],
        'a repeat with a trailing slash' => ['/crop_rep/'],
    ]);

    it('refuses a repeat that has left the template', function () {
        $operation = importWorkbook($this->template, workbookPath('template-v2.xlsx'));

        expect($operation->status)->toBe(OperationStatus::Succeeded);

        expectMappingRefused(fn () => mappingSet($this->template->refresh(), '/asset_rep', $this->target), OwnerContentRefused::MAPPING_PATH_UNKNOWN);
    });

    it('refuses a repeat that only an owner\'s content has', function () {
        $module = Module::factory()->ownedBy($this->team)->create(['template_id' => $this->template->id, 'key' => 'extra']);
        $variant = ModuleVariant::factory()->create(['module_id' => $module->id]);
        SurveyRow::factory()->repeat()->create(['module_variant_id' => $variant->id, 'name' => 'team_rep']);

        expectMappingRefused(fn () => mappingSet($this->template, '/team_rep', $this->target), OwnerContentRefused::MAPPING_PATH_UNKNOWN);
    });
});

describe('the table', function () {
    it('refuses an owner\'s table for a shared template', function () {
        $theirs = DataTable::factory()->ownedBy($this->team)->create();

        expectMappingRefused(fn () => mappingSet($this->template, '/crop_rep', $theirs), OwnerContentRefused::MAPPING_TABLE_NOT_PERMITTED);
    });

    it('lets a private template use a shared table or its owner\'s, and no other owner\'s', function (string $whose, bool $permitted) {
        $private = importedTemplate(attributes: ['owner_id' => $this->team->id]);
        $table = match ($whose) {
            'shared' => $this->target,
            'the template owner\'s' => DataTable::factory()->ownedBy($this->team)->create(),
            'another owner\'s' => DataTable::factory()->ownedBy(Team::factory()->create())->create(),
        };

        if (! $permitted) {
            expectMappingRefused(fn () => mappingSet($private, '/crop_rep', $table), OwnerContentRefused::MAPPING_TABLE_NOT_PERMITTED);

            return;
        }

        mappingSet($private, '/crop_rep', $table);

        expect(mappingAt($private, '/crop_rep')->data_table_id)->toBe($table->id);
    })->with([
        'shared' => ['shared', true],
        'the template owner\'s' => ['the template owner\'s', true],
        'another owner\'s' => ['another owner\'s', false],
    ]);

    it('refuses a table that holds a variable of a question\'s name and another type, and changes nothing', function (string $path, string $name, string $incoming) {
        Variable::factory()->create(['data_table_id' => $this->target->id, 'name' => $name, 'type' => 'text']);
        $before = contentSnapshot(MAPPING_TABLES);

        try {
            mappingSet($this->template, $path, $this->target);
            $refused = null;
        } catch (OwnerContentRefused $exception) {
            $refused = $exception;
        }

        expect($refused?->reason())->toBe(OwnerContentRefused::VARIABLE_TYPE_CONFLICT)
            ->and($refused->params)->toBe(['name' => $name, 'table' => 'all_crops', 'existing' => 'text', 'incoming' => $incoming])
            ->and(contentSnapshot(MAPPING_TABLES))->toBe($before);
    })->with([
        'at the top level' => ['', 'hh_size', 'integer'],
        'at the top level, inside a group' => ['', 'region', 'select_one'],
        'in a repeat' => ['/crop_rep', 'area', 'decimal'],
        'in a nested repeat' => ['/crop_rep/plot_rep', 'plot_trees', 'integer'],
    ]);

    it('accepts a table whose variables do not meet a question of the path with another type', function (array $variable) {
        Variable::factory()->create(['data_table_id' => $this->target->id, ...$variable]);

        mappingSet($this->template, '/crop_rep', $this->target);

        expect(mappingAt($this->template, '/crop_rep')->data_table_id)->toBe($this->target->id);
    })->with([
        'the same name and type' => [['name' => 'area', 'type' => 'decimal']],
        'the name of a question of the nested repeat' => [['name' => 'plot_trees', 'type' => 'text']],
        'the name of a question of the top level' => [['name' => 'hh_size', 'type' => 'text']],
        'the name of the repeat itself' => [['name' => 'plot_rep', 'type' => 'text']],
        'a retired variable of another type' => [['name' => 'area', 'type' => 'text', 'retired_at' => '2026-01-01 00:00:00']],
    ]);
});

describe('the change', function () {
    it('points the template\'s mapping at the table and records that an administrator chose it', function () {
        $default = mappingAt($this->template, '/crop_rep');

        $returned = mappingSet($this->template, '/crop_rep', $this->target);

        expect($default->is_override)->toBeFalse()
            ->and($returned->id)->toBe($default->id)
            ->and($default->refresh()->only(['data_table_id', 'is_override']))->toBe(['data_table_id' => $this->target->id, 'is_override' => true])
            ->and(DataMapping::query()->where('template_id', $this->template->id)->where('path', '/crop_rep')->count())->toBe(1)
            ->and(mappingAt($this->template, '')->is_override)->toBeFalse()
            ->and(mappingAt($this->template, '/crop_rep/plot_rep')->is_override)->toBeFalse();
    });

    it('makes the mapping when the template has none at the path', function () {
        $template = templateWithModules(['household']);

        $mapping = mappingSet($template, '', $this->target);

        expect($mapping->exists)->toBeTrue()
            ->and(mappingAt($template, '')->only(['data_table_id', 'is_override']))->toBe(['data_table_id' => $this->target->id, 'is_override' => true]);
    });

    it('removes the table left behind, with its shared variables, when nothing uses it', function () {
        $left = mappingTable($this->template, '/crop_rep');
        $variables = mappingVariables($left);

        mappingSet($this->template, '/crop_rep', $this->target);

        expect($variables)->toBe(['area', 'crop', 'crop_uses'])
            ->and(DataTable::query()->whereKey($left->id)->exists())->toBeFalse()
            ->and(mappingVariables($left))->toBe([])
            ->and(DataTable::query()->whereKey(mappingTable($this->template, '/crop_rep/plot_rep')->id)->exists())->toBeTrue()
            ->and(mappingVariables(mappingTable($this->template, '/crop_rep/plot_rep')))->toBe(['plot_name', 'plot_trees']);
    });

    it('keeps the table left behind, with its variables, while something uses it', function (string $use) {
        $left = mappingTable($this->template, '/crop_rep');
        match ($use) {
            'it holds a record' => Record::factory()->create(['data_table_id' => $left->id]),
            'another template maps to it' => DataMapping::factory()->repeat('/crop_rep')->create(['data_table_id' => $left->id]),
            'another path of the template maps to it' => mappingSet($this->template, '/asset_rep', $left),
            'an owner has a variable in it' => Variable::factory()->ownedBy($this->team)->create(['data_table_id' => $left->id, 'name' => 'team_note']),
        };

        mappingSet($this->template, '/crop_rep', $this->target);

        expect(DataTable::query()->whereKey($left->id)->exists())->toBeTrue()
            ->and(array_values(array_diff(mappingVariables($left), ['team_note'])))->toBe(['area', 'crop', 'crop_uses'])
            ->and(mappingAt($this->template, '/crop_rep')->data_table_id)->toBe($this->target->id);
    })->with([
        'it holds a record',
        'another template maps to it',
        'another path of the template maps to it',
        'an owner has a variable in it',
    ]);

    it('marks every form of the template, and no form of another template', function () {
        $otherForm = formOf($this->template);
        $elsewhere = formOf(templateWithModules(['household']), $this->team);

        mappingSet($this->template, '/crop_rep', $this->target);

        expect(staleReasons($this->form, $otherForm, $elsewhere))->toBe([
            $this->form->id => MarkFormsStale::DATA_MAPPING,
            $otherForm->id => MarkFormsStale::DATA_MAPPING,
            $elsewhere->id => null,
        ]);
    });

    it('writes nothing and marks nothing for the table the path already maps to', function (string $already) {
        if ($already === 'chosen before') {
            mappingSet($this->template, '/crop_rep', $this->target);
            clearStale($this->form);
        }

        $table = mappingTable($this->template, '/crop_rep');
        $this->travel(1)->hours();
        $before = contentSnapshot(MAPPING_TABLES);

        $returned = mappingSet($this->template, '/crop_rep', $table);

        expect(contentSnapshot(MAPPING_TABLES))->toBe($before)
            ->and($returned->id)->toBe(mappingAt($this->template, '/crop_rep')->id);
    })->with(['chosen before', 'made by the import']);

    it('shows in every form of the template as it resolves, with variables for the build to make', function () {
        $otherForm = formOf($this->template);

        mappingSet($this->template, '/crop_rep', $this->target);

        $mapping = resolveForm($this->form)->mappings['/crop_rep'];

        expect([$mapping->dataTableId, $mapping->dataTableName, $mapping->tableOwnerId, $mapping->origin])->toBe([$this->target->id, 'all_crops', null, ResolvedMapping::TEMPLATE])
            ->and(array_map(fn (ResolvedVariable $variable): array => [$variable->name, $variable->variableId], $mapping->variables))->toBe([['crop', null], ['area', null], ['crop_uses', null]])
            ->and(resolveForm($otherForm)->mappings['/crop_rep']->dataTableId)->toBe($this->target->id)
            ->and(resolveForm($this->form)->mappings['/crop_rep/plot_rep']->dataTableId)->toBe(mappingTable($this->template, '/crop_rep/plot_rep')->id)
            ->and(mappingVariables($this->target))->toBe([]);
    });
});
