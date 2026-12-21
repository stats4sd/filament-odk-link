<?php

/*
 * F4, L18 and L19: template text is one row per item, field and language, it is only ever written to a
 * template item, and removing it never removes what an owner wrote.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

beforeEach(fn () => prepareImports());

/** @return list<object> Every group of template text that is not one row per item, field and language. */
function duplicatedTemplateTexts(): array
{
    return DB::table('odk_texts')
        ->whereNull('owner_id')
        ->groupBy('item_type', 'item_id', 'field', 'language_id')
        ->havingRaw('count(*) > 1')
        ->get(['item_type', 'item_id'])
        ->all();
}

it('stores one text row per item, field and language for a list two modules use', function () {
    $english = WorkbookBuilder::ENGLISH;
    $template = Template::factory()->create();
    $path = WorkbookBuilder::small()->survey([
        ['module' => 'first', 'type' => 'select_one yn', 'name' => 'consent', "label::{$english}" => 'Consent given?'],
        ['module' => 'second', 'type' => 'select_one yn', 'name' => 'again', "label::{$english}" => 'Still?'],
    ])->path();

    importWorkbook($template, $path);
    importWorkbook($template, WorkbookEditor::open($path)->save());

    expect(duplicatedTemplateTexts())->toBe([])
        ->and(DB::table('odk_texts')->where('item_type', 'odk_choice')->count())->toBe(2)
        ->and(baseChoice($template, 'yn', '1')->texts()->pluck('text')->all())->toBe(['Yes']);
});

it('stores all three languages on a filtered choice, once each', function () {
    $template = importedTemplate();
    $texts = baseChoice($template, 'district', 'central', 'south')->texts()->with('language')->get();

    expect($texts->pluck('language.tag')->sort()->values()->all())->toBe(['en', 'fr', 'fr-SN'])
        ->and($texts->pluck('field')->unique()->count())->toBe(1)
        ->and(duplicatedTemplateTexts())->toBe([]);
});

it('writes no template text to an owner\'s choice or row', function () {
    $template = importedTemplate();
    $team = Team::factory()->create();
    $ownChoice = Choice::factory()->ownedBy($team)->create(['choice_list_id' => baseList($template, 'crop_list')->id, 'name' => 'maize']);
    $ownModule = Module::factory()->ownedBy($team)->create(['template_id' => $template->id]);
    $ownRow = SurveyRow::factory()->create(['module_variant_id' => ModuleVariant::factory()->create(['module_id' => $ownModule->id])->id, 'name' => 'respondent_name']);

    importWorkbook($template, workbookPath('template-v2.xlsx'));

    expect(DB::table('odk_texts')->where('item_type', 'odk_choice')->where('item_id', $ownChoice->id)->count())->toBe(0)
        ->and(DB::table('odk_texts')->where('item_type', 'odk_survey_row')->where('item_id', $ownRow->id)->count())->toBe(0);
});

it('updates a changed label in place and leaves the other text rows unwritten', function () {
    $template = importedTemplate();
    $label = baseRow($template, 'hh_size')->texts()->where('field', 'label')->where('language_id', languageId('en'))->firstOrFail();
    $other = baseRow($template, 'hh_size')->texts()->where('field', 'label')->where('language_id', languageId('fr'))->firstOrFail();

    $this->travel(5)->minutes();
    // hh_size is row 4 of the survey sheet.
    $operation = importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->set('survey', 'label::English (en)', 4, 'Household size')->save());

    expect($operation->counts)->toMatchArray(['texts_updated' => 1, 'texts_created' => 0, 'texts_removed' => 0, 'rows_updated' => 0])
        ->and($label->fresh()->text)->toBe('Household size')
        ->and($other->fresh()->updated_at->equalTo($other->updated_at))->toBeTrue();
});

it('removes the template text of a blanked label, keeps the owner\'s and reports it', function () {
    $template = importedTemplate();
    $team = Team::factory()->create();
    $maize = baseChoice($template, 'crop_list', 'maize');
    $french = languageId('fr');
    $wording = Text::factory()->forItem($maize)->ownedBy($team)->create(['language_id' => $french, 'text' => 'Maïs blanc']);
    $templateText = $maize->texts()->whereNull('owner_id')->where('language_id', $french)->firstOrFail();

    // maize is the seventh choice of the sheet (row 8).
    $operation = importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->set('choices', 'label::French (fr)', 8, null)->save());

    $issue = importIssues($operation, 'source_text_removed');

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and(Text::query()->find($templateText->id))->toBeNull()
        ->and($wording->fresh()->text)->toBe('Maïs blanc')
        ->and($maize->fresh()->retired_at)->toBeNull()
        ->and($issue)->toHaveCount(1)
        ->and($issue[0]->params)->toMatchArray(['kind' => 'choice', 'name' => 'maize', 'field' => 'label', 'tag' => 'fr', 'owners' => [$team->id]]);
});

it('removes blanked template text without a report when no owner has text there', function () {
    $template = importedTemplate();
    $operation = importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->set('choices', 'label::French (fr)', 8, null)->save());

    expect($operation->counts['texts_removed'])->toBe(1)
        ->and(importIssues($operation, 'source_text_removed'))->toBe([]);
});
