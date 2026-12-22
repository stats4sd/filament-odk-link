<?php

/*
 * F3, F17 and L13: the sweep removes base content of the imported template that left the workbook, and
 * nothing else. It does not depend on what the workbook contains to run, and it never reaches another
 * template or an owner.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\DeletionScenarios;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

beforeEach(fn () => prepareImports());

/**
 * Every content row under any other template, and every row of an owner under any template, exactly as
 * stored. Built from its own queries, not from the import's idea of what base content is.
 */
function contentOutside(Template $template): array
{
    $rows = fn ($query): array => $query->orderBy('id')->get()->mapWithKeys(fn (object $row): array => [$row->id => (array) $row])->all();
    $modules = DB::table('odk_modules')->where('template_id', '<>', $template->id);
    $variants = DB::table('odk_module_variants')->whereIn('module_id', $modules->clone()->select('id'));
    $surveyRows = DB::table('odk_survey_rows')->whereIn('module_variant_id', $variants->clone()->select('id'));
    $lists = DB::table('odk_choice_lists')->where('template_id', '<>', $template->id);
    $choices = DB::table('odk_choices')->whereIn('choice_list_id', $lists->clone()->select('id'));
    $mappings = DB::table('odk_data_mappings')->where('template_id', '<>', $template->id);

    return [
        // Without the forms' selections and stale mark, which the import's form sync writes (FormSyncOnImportTest).
        'of owners' => ownerContentAnImportLeaves(),
        'modules' => $rows($modules),
        'variants' => $rows($variants),
        'rows' => $rows($surveyRows),
        'lists' => $rows($lists),
        'choices' => $rows($choices),
        'texts' => $rows(DB::table('odk_texts')->where(fn ($query) => $query
            ->where(fn ($query) => $query->where('item_type', 'odk_survey_row')->whereIn('item_id', $surveyRows->clone()->select('id')))
            ->orWhere(fn ($query) => $query->where('item_type', 'odk_choice')->whereIn('item_id', $choices->clone()->select('id'))))),
        'attachments' => $rows(DB::table('odk_template_attachments')->where('template_id', '<>', $template->id)),
        'mappings' => $rows($mappings),
        'tables' => $rows(DB::table('odk_data_tables')->whereIn('id', $mappings->clone()->select('data_table_id'))),
        'variables' => $rows(DB::table('odk_variables')->whereIn('data_table_id', $mappings->clone()->select('data_table_id'))),
    ];
}

it('changes no row of another template or of an owner, whatever is imported into the first', function () {
    $template = importedTemplate();
    $other = importedTemplate('template-v2.xlsx');
    ChoiceList::factory()->create(['template_id' => $other->id, 'list_name' => 'empty_elsewhere']);
    $team = Team::factory()->create();
    DeletionScenarios::teamFormOn($template, $team);
    ChoiceList::factory()->ownedBy($team)->create(['template_id' => $template->id, 'list_name' => 'empty_of_the_team']);
    $before = contentOutside($template);

    $this->travel(5)->minutes();

    foreach ([workbookPath('template-v2.xlsx'), WorkbookBuilder::small()->path(), workbookPath('template-v1.xlsx')] as $path) {
        expect(importWorkbook($template, $path)->status)->toBe(OperationStatus::Succeeded)
            ->and(contentOutside($template))->toBe($before);
    }

    expect(count($before['rows']) + count($before['texts']) + count($before['choices']))->toBeGreaterThan(150)
        ->and(array_sum(array_map(count(...), $before['of owners'])))->toBeGreaterThan(12);
});

it('sweeps a template whose new workbook has no choices sheet', function () {
    $template = importedTemplate();
    $path = WorkbookBuilder::small()->withoutSheet('choices')->survey([
        ['module' => 'people', 'type' => 'text', 'name' => 'full_name', 'label::' . WorkbookBuilder::ENGLISH => 'Name'],
    ])->path();

    $operation = importWorkbook($template, $path);

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($template->choiceLists()->count())->toBe(0)
        ->and(DB::table('odk_choices')->count())->toBe(0)
        ->and(DB::table('odk_texts')->where('item_type', 'odk_choice')->count())->toBe(0)
        ->and($template->modules()->pluck('key')->all())->toBe(['people'])
        ->and(DB::table('odk_survey_rows')->pluck('name')->all())->toBe(['full_name'])
        ->and(DeletionScenarios::orphans())->toBe(['texts' => 0, 'media' => 0, 'operations' => 0]);
});

it('sweeps a list that has no choice', function () {
    $template = importedTemplate();
    $empty = ChoiceList::factory()->create(['template_id' => $template->id, 'list_name' => 'left_empty']);

    importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->save());

    expect(ChoiceList::query()->find($empty->id))->toBeNull();
});

it('removes a list and its choices and text once the workbook drops it and nothing depends on it', function () {
    $template = importedTemplate('template-v2.xlsx');
    $yn = baseList($template, 'yn');
    $choiceIds = $yn->choices()->pluck('id')->all();

    $operation = importWorkbook($template, workbookPath('template-v1.xlsx'));

    expect(ChoiceList::query()->find($yn->id))->toBeNull()
        ->and(DB::table('odk_choices')->whereIn('id', $choiceIds)->count())->toBe(0)
        ->and(DB::table('odk_texts')->where('item_type', 'odk_choice')->whereIn('item_id', $choiceIds)->count())->toBe(0)
        ->and($template->modules()->where('key', 'assets')->exists())->toBeFalse()
        ->and($operation->counts)->toMatchArray(['lists_removed' => 1, 'modules_removed' => 1, 'lists_retired' => 0, 'modules_retired' => 0]);
});

it('leaves every label in place when the import fails', function () {
    $template = importedTemplate();
    $before = contentSnapshot();

    $operation = importWorkbook($template, workbookPath('malformed/missing-choice-list.xlsx'));

    expect($operation->status)->toBe(OperationStatus::Failed)
        ->and(contentSnapshot())->toBe($before);
});
