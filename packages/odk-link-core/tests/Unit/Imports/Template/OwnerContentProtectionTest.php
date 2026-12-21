<?php

/*
 * F2 and L12: nothing an owner has under a template is changed or removed by an import, whatever the
 * workbook drops. The team here has one of every kind of owner content (DeletionScenarios::teamFormOn()).
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\HiddenChoice;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\DeletionScenarios;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

beforeEach(fn () => prepareImports());

/**
 * v1 without the module `closing` (rows 28 and 29 of the survey sheet) and without the list `crop_list` (rows
 * 8 to 10 of the choices sheet; its question, row 14, becomes a text). `DeletionScenarios::teamFormOn()`
 * builds on the first module and list by key, which are these two: the module the team replaced and
 * selected, and the list it hid a choice of and added a choice to.
 */
function v1WithoutClosingAndCropList(Template $template, Team $team): string
{
    expect(Module::query()->whereIn('id', ModuleVariant::query()->where('owner_id', $team->id)->select('module_id'))->value('key'))->toBe('closing')
        ->and(ChoiceList::query()->whereIn('id', Choice::query()->where('owner_id', $team->id)->select('choice_list_id'))->value('list_name'))->toBe('crop_list');

    return WorkbookEditor::open(workbookPath('template-v1.xlsx'))
        ->removeRow('survey', 29)->removeRow('survey', 28)
        ->set('survey', 'type', 14, 'text')
        ->removeRow('choices', 10)->removeRow('choices', 9)->removeRow('choices', 8)
        ->save();
}

it('leaves every owner row as it was through a replacement, and through the loss of what it was built on', function () {
    $template = importedTemplate();
    $team = Team::factory()->create();
    $form = DeletionScenarios::teamFormOn($template, $team);
    $before = ownerContentAnImportLeaves();
    $chosen = selectionsOf($form);

    $this->travel(5)->minutes();
    $second = importWorkbook($template, workbookPath('template-v2.xlsx'));

    // The import gives the form the template modules it lacked. What the team had chosen stays, in its order.
    expect($second->status)->toBe(OperationStatus::Succeeded)
        ->and(ownerContentAnImportLeaves())->toBe($before)
        ->and($chosen)->toHaveCount(2)
        ->and(selectionsWithout(selectionsOf($form), 'household', 'assets', 'crops', 'livelihoods'))->toBe($chosen);

    $third = importWorkbook($template, v1WithoutClosingAndCropList($template, $team));

    expect($third->status)->toBe(OperationStatus::Succeeded, json_encode($third->context['issues']))
        ->and(ownerContentAnImportLeaves())->toBe($before)
        ->and(selectionsWithout(selectionsOf($form), 'household', 'assets', 'crops', 'livelihoods'))->toBe($chosen)
        ->and(array_sum(array_map(count(...), $before)))->toBeGreaterThan(12);
});

it('retires, and does not remove, the module, the list and the choices an owner depends on', function () {
    $template = importedTemplate();
    $team = Team::factory()->create();
    DeletionScenarios::teamFormOn($template, $team);
    $closing = baseModule($template, 'closing');
    $cropList = baseList($template, 'crop_list');
    $hidden = HiddenChoice::query()->where('owner_id', $team->id)->firstOrFail()->choice_id;
    $worded = Text::query()->where('owner_id', $team->id)->where('item_type', 'odk_survey_row')->whereIn('item_id', SurveyRow::query()->where('module_variant_id', $closing->templateVariant->id)->select('id'))->firstOrFail();
    $replacementRows = SurveyRow::query()->where('module_variant_id', ModuleVariant::query()->where('module_id', $closing->id)->where('owner_id', $team->id)->valueOrFail('id'))->pluck('id')->all();

    $operation = importWorkbook($template, v1WithoutClosingAndCropList($template, $team));

    $retained = collect(importIssues($operation, 'content_retained'))->map(fn ($issue) => "{$issue->params['kind']}:{$issue->params['name']}")->sort()->values()->all();

    expect($closing->refresh()->retired_at)->not->toBeNull()
        ->and($closing->templateVariant)->not->toBeNull()
        ->and($cropList->refresh()->retired_at)->not->toBeNull()
        ->and($cropList->choices()->whereNull('owner_id')->whereNotNull('retired_at')->count())->toBe(3)
        ->and(DB::table('odk_choices')->where('id', $hidden)->exists())->toBeTrue()
        ->and(SurveyRow::query()->find($worded->item_id)->retired_at)->not->toBeNull()
        ->and(SurveyRow::query()->whereIn('id', $replacementRows)->count())->toBe(count($replacementRows))
        ->and($retained)->toBe(['choice_list:crop_list', 'module:closing', 'question:' . SurveyRow::query()->findOrFail($worded->item_id)->name])
        ->and(collect(importIssues($operation, 'content_retained'))->every(fn ($issue) => $issue->params['owners'] === [$team->id]))->toBeTrue()
        // The rows of the module no owner has text on are gone: retiring the module keeps only what is depended on.
        ->and(SurveyRow::query()->where('module_variant_id', $closing->templateVariant->id)->count())->toBe(1);
});

it('brings a retired module back as it was when the workbook has it again', function () {
    $template = importedTemplate();
    $team = Team::factory()->create();
    DeletionScenarios::teamFormOn($template, $team);
    $closing = baseModule($template, 'closing');
    $closing->update(['is_replaceable' => true, 'label' => 'The end']);

    importWorkbook($template, v1WithoutClosingAndCropList($template, $team));
    $operation = importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->save());

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($closing->refresh()->retired_at)->toBeNull()
        ->and($closing->only(['label', 'is_replaceable']))->toBe(['label' => 'The end', 'is_replaceable' => true])
        ->and(baseList($template, 'crop_list')->retired_at)->toBeNull()
        ->and(baseList($template, 'crop_list')->choices()->whereNull('owner_id')->whereNotNull('retired_at')->count())->toBe(0)
        ->and(SurveyRow::query()->where('module_variant_id', $closing->templateVariant->id)->whereNotNull('retired_at')->count())->toBe(0)
        ->and(SurveyRow::query()->where('module_variant_id', $closing->templateVariant->id)->count())->toBe(2);
});
