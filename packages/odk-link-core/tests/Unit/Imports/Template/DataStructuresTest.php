<?php

/*
 * L85: every import leaves the template with the data tables, mappings and variables its structure needs,
 * never shares a table by accident, and never undoes an administrator's mapping.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Models\DataMapping;
use Stats4sd\OdkLink\Core\Models\DataTable;
use Stats4sd\OdkLink\Core\Models\Record;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\Variable;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

beforeEach(fn () => prepareImports());

/** @return array<string, string> Path => name of the table it maps to. */
function mappedTables(Template $template): array
{
    return DB::table('odk_data_mappings')
        ->join('odk_data_tables', 'odk_data_tables.id', '=', 'odk_data_mappings.data_table_id')
        ->where('template_id', $template->id)
        ->orderBy('odk_data_mappings.id')
        ->pluck('odk_data_tables.name', 'path')
        ->all();
}

function tableAt(Template $template, string $path): DataTable
{
    return DataTable::query()->findOrFail($template->dataMappings()->where('path', $path)->valueOrFail('data_table_id'));
}

it('gives the root and every repeat a table with the variables of its own questions', function () {
    $template = importedTemplate();

    expect(mappedTables($template))->toBe([
        '' => 'synthetic_household_survey',
        '/crop_rep' => 'synthetic_household_survey_crop_rep',
        '/crop_rep/plot_rep' => 'synthetic_household_survey_plot_rep',
        '/asset_rep' => 'synthetic_household_survey_asset_rep',
    ])
        ->and(tableAt($template, '/crop_rep')->variables()->orderBy('position')->pluck('name')->all())->toBe(['crop', 'area', 'crop_uses'])
        ->and(tableAt($template, '/crop_rep/plot_rep')->variables()->orderBy('position')->pluck('name')->all())->toBe(['plot_name', 'plot_trees'])
        ->and(tableAt($template, '/asset_rep')->variables()->orderBy('id')->pluck('type', 'name')->all())->toBe(['asset_name' => 'text', 'asset_count' => 'integer'])
        ->and(tableAt($template, '')->variables()->pluck('name')->all())->not->toContain('hh_group', 'livelihoods_note', 'end_note', '__end:hh_group')
        ->and(Variable::query()->where('name', 'district')->firstOrFail()->only(['type', 'label', 'choice_list_id']))->toBe(['type' => 'select_one', 'label' => 'District', 'choice_list_id' => baseList($template, 'district')->id])
        ->and(tableAt($template, '')->owner_id)->toBeNull();
});

it('retires the variable of a question that left and creates the one that came', function () {
    $template = importedTemplate();
    $nChildren = tableAt($template, '')->variables()->where('name', 'n_children')->firstOrFail();

    importWorkbook($template, workbookPath('template-v2.xlsx'));

    expect($nChildren->refresh()->retired_at)->not->toBeNull()
        ->and(tableAt($template, '')->variables()->where('name', 'n_under5')->whereNull('retired_at')->exists())->toBeTrue()
        ->and(tableAt($template, '')->variables()->whereIn('name', ['owns_livestock', 'livestock_count'])->count())->toBe(2);
});

it('removes the default mapping of a repeat that left, with a table nothing else can reach', function () {
    $template = importedTemplate();
    $table = tableAt($template, '/asset_rep');

    importWorkbook($template, workbookPath('template-v2.xlsx'));

    expect(array_keys(mappedTables($template)))->toBe(['', '/crop_rep', '/crop_rep/plot_rep'])
        ->and(DataTable::query()->find($table->id))->toBeNull()
        ->and(Variable::query()->where('data_table_id', $table->id)->count())->toBe(0);
});

it('keeps the table of a repeat that left when it holds records', function () {
    $template = importedTemplate();
    $table = tableAt($template, '/asset_rep');
    Record::factory()->create(['data_table_id' => $table->id]);

    $operation = importWorkbook($template, workbookPath('template-v2.xlsx'));

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($template->dataMappings()->where('path', '/asset_rep')->exists())->toBeFalse()
        ->and(DataTable::query()->find($table->id))->not->toBeNull()
        ->and($table->variables()->count())->toBe(2);
});

it('keeps an override through a replacement, and reports it once its repeat is gone', function () {
    $template = importedTemplate();
    $shared = DataTable::factory()->create(['name' => 'all_assets']);
    $template->dataMappings()->where('path', '/asset_rep')->firstOrFail()->forceFill(['data_table_id' => $shared->id, 'is_override' => true])->save();

    $same = importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->save());
    $mapping = $template->dataMappings()->where('path', '/asset_rep')->firstOrFail();

    expect($mapping->data_table_id)->toBe($shared->id)
        ->and($mapping->is_override)->toBeTrue()
        ->and($shared->variables()->orderBy('id')->pluck('name')->all())->toBe(['asset_name', 'asset_count'])
        ->and(importIssues($same, 'mapping_path_absent'))->toBe([]);

    $replaced = importWorkbook($template, workbookPath('template-v2.xlsx'));
    $absent = importIssues($replaced, 'mapping_path_absent');

    expect($mapping->fresh()->data_table_id)->toBe($shared->id)
        ->and($absent)->toHaveCount(1)
        ->and($absent[0]->params)->toBe(['path' => '/asset_rep', 'table' => 'all_assets']);
});

it('never shares a table with another template because the names match', function () {
    $first = importedTemplate();
    $second = importedTemplate();
    $private = importedTemplate(attributes: ['owner_id' => Team::factory()->create()->id]);

    expect(mappedTables($second)[''])->toBe('synthetic_household_survey_2')
        ->and(mappedTables($second)['/crop_rep'])->toBe('synthetic_household_survey_crop_rep_2')
        ->and(tableAt($second, '')->id)->not->toBe(tableAt($first, '')->id)
        ->and(mappedTables($private)[''])->toBe('synthetic_household_survey')
        ->and(tableAt($private, '')->owner_id)->toBe($private->owner_id);
});

it('names the tables after the template\'s Central form id when the workbook has no form id', function () {
    $template = Template::factory()->create();
    importWorkbook($template, WorkbookBuilder::small()->withoutSheet('settings')->path());

    expect(mappedTables($template))->toBe(['' => $template->central_form_id]);
});

it('refuses a question that would change the type of a variable another template also feeds', function () {
    $english = WorkbookBuilder::ENGLISH;
    $first = Template::factory()->create();
    importWorkbook($first, WorkbookBuilder::small()->path());

    $second = Template::factory()->create();
    DataMapping::factory()->root()->override()->create(['template_id' => $second->id, 'data_table_id' => tableAt($first, '')->id]);

    $operation = importWorkbook($second, WorkbookBuilder::small()->survey([
        ['module' => 'people', 'type' => 'text', 'name' => 'age', "label::{$english}" => 'Age band'],
        ['module' => 'people', 'type' => 'text', 'name' => 'nickname', "label::{$english}" => 'Nickname'],
    ])->settings(['form_id' => 'second_form', 'default_language' => $english])->path());

    $conflict = importIssues($operation, 'variable_type_conflict');

    expect($operation->status)->toBe(OperationStatus::Failed)
        ->and($operation->failure_code)->toBe('workbook_invalid')
        ->and($conflict)->toHaveCount(1)
        ->and($conflict[0]->params)->toBe(['name' => 'age', 'table' => 'small_workbook', 'existing' => 'integer', 'incoming' => 'text'])
        ->and($conflict[0]->isError())->toBeTrue()
        ->and($second->modules()->count())->toBe(0)
        ->and($second->refresh()->current_revision_id)->toBeNull()
        ->and(tableAt($first, '')->variables()->orderBy('id')->pluck('type', 'name')->all())->toBe(['full_name' => 'text', 'age' => 'integer', 'consent' => 'select_one'])
        ->and(DB::table('odk_data_mappings')->where('data_table_id', tableAt($first, '')->id)->count())->toBe(2);
});

it('lets a second template feed the same table when its questions agree, and keeps the first\'s variables live', function () {
    $first = Template::factory()->create();
    importWorkbook($first, WorkbookBuilder::small()->path());
    $second = Template::factory()->create();
    DataMapping::factory()->root()->override()->create(['template_id' => $second->id, 'data_table_id' => tableAt($first, '')->id]);

    $operation = importWorkbook($second, WorkbookBuilder::small()->survey([
        ['module' => 'people', 'type' => 'integer', 'name' => 'age', 'label::' . WorkbookBuilder::ENGLISH => 'Age'],
    ])->path());

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and(tableAt($first, '')->variables()->whereNull('retired_at')->orderBy('id')->pluck('name')->all())->toBe(['full_name', 'age', 'consent']);
});
