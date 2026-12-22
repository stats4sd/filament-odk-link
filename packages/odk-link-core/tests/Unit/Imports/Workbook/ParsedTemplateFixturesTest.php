<?php

/*
 * The two template revisions parse to what tests/fixtures/README.md says they contain. C3b imports exactly
 * these values.
 */

use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedChoice;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedChoiceList;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedModule;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedRepeat;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedSurveyRow;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedWorkbook;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookLanguage;

/** @return array<string, list<string>>  Module key => row names. */
function templateModules(ParsedWorkbook $workbook): array
{
    $modules = [];

    foreach ($workbook->modules as $module) {
        $modules[$module->key] = array_map(fn (ParsedSurveyRow $row) => $row->name, $module->rows);
    }

    return $modules;
}

/** @return array<string, list<string>>  List name => choice names. */
function templateChoices(ParsedWorkbook $workbook): array
{
    $lists = [];

    foreach ($workbook->choiceLists as $list) {
        $lists[$list->listName] = array_map(fn (ParsedChoice $choice) => $choice->name, $list->choices);
    }

    return $lists;
}

it('parses revision 1 of the template to the documented shape', function () {
    $workbook = parseWorkbook(workbookPath('template-v1.xlsx'));

    expect($workbook->issues->isEmpty())->toBeTrue()
        ->and(templateModules($workbook))->toBe([
            'household' => ['hh_group', 'respondent_name', 'hh_size', 'n_children', 'region', 'district', 'village', 'farm', 'location', 'photo', '__end:hh_group'],
            'crops' => ['crop_rep', 'crop', 'area', 'crop_uses', 'plot_rep', 'plot_name', 'plot_trees', '__end:plot_rep', '__end:crop_rep'],
            'livelihoods' => ['livelihoods_note', 'income', 'asset_rep', 'asset_name', 'asset_count', '__end:asset_rep'],
            'closing' => ['hh_label', 'end_note'],
        ])
        ->and(array_map(fn (ParsedModule $module) => $module->position, $workbook->modules))->toBe([1, 2, 3, 4])
        ->and(templateChoices($workbook))->toBe([
            'region' => ['north', 'south'],
            'district' => ['upper', 'central', 'central', 'lower'],
            'crop_list' => ['maize', 'beans', 'millet'],
            'crop_use' => ['food', 'sale', 'feed'],
            'income_src' => ['farm', 'trade', 'wage'],
        ])
        ->and(array_map(fn (ParsedChoiceList $list) => $list->used, $workbook->choiceLists))->toBe([true, true, true, true, true])
        ->and(array_map(fn (WorkbookLanguage $language) => [$language->header, $language->tag, $language->name], $workbook->languages))->toBe([
            ['English (en)', 'en', 'English'],
            ['French (fr)', 'fr', 'French'],
            ['French - Senegal (fr-SN)', 'fr-SN', 'French - Senegal'],
        ])
        ->and(array_map(fn (ParsedRepeat $repeat) => $repeat->path, $workbook->repeats))->toBe(['/crop_rep', '/crop_rep/plot_rep', '/asset_rep'])
        ->and($workbook->settings->sheetPresent)->toBeTrue()
        ->and($workbook->settings->values)->toBe([
            'form_title' => 'Synthetic Household Survey',
            'form_id' => 'synthetic_household_survey',
            'version' => '2026010101',
            'default_language' => 'English (en)',
            'instance_name' => 'concat(${respondent_name}, " - ", ${region})',
            'allow_choice_duplicates' => 'yes',
        ])
        ->and($workbook->settings->defaultLanguageTag)->toBe('en')
        ->and($workbook->settings->instanceName)->toBe('concat(${respondent_name}, " - ", ${region})');
});

it('reads the types, lists, expressions and regional text of revision 1', function () {
    $workbook = parseWorkbook(workbookPath('template-v1.xlsx'));
    $hhSize = $workbook->surveyRow('hh_size');
    $texts = fn (ParsedSurveyRow $row) => array_map(fn ($text) => "{$text->field->value}:{$text->languageTag}", $row->texts);

    expect($workbook->surveyRow('district')->listName)->toBe('district')
        ->and($workbook->surveyRow('district')->columns['choice_filter'])->toBe('region=${region}')
        ->and($workbook->surveyRow('crop_uses')->baseType)->toBe('select_multiple')
        ->and($workbook->surveyRow('village')->attachmentName)->toBe('villages.csv')
        ->and($workbook->surveyRow('photo')->columns['parameters'])->toBe('max-pixels=1024')
        ->and($workbook->surveyRow('hh_label')->baseType)->toBe('calculate')
        ->and($hhSize->columns['constraint'])->toBe('. >= 0 and . <= 50')
        ->and($hhSize->columns['required'])->toBe('yes')
        ->and($texts($hhSize))->toBe(['label:en', 'label:fr', 'label:fr-SN', 'hint:en', 'hint:fr', 'constraint_message:en', 'constraint_message:fr', 'constraint_message:fr-SN'])
        ->and($texts($workbook->surveyRow('livelihoods_note')))->toBe(['label:en', 'label:fr', 'label:fr-SN', 'image:en', 'image:fr', 'image:fr-SN'])
        ->and($workbook->surveyRow('__end:hh_group')->texts)->toBe([]);
});

it('parses revision 2 with exactly the changes the README lists', function () {
    $first = parseWorkbook(workbookPath('template-v1.xlsx'));
    $second = parseWorkbook(workbookPath('template-v2.xlsx'));
    $hashes = fn (ParsedWorkbook $workbook) => array_column(array_map(fn (ParsedModule $module) => [$module->key, $module->contentHash], $workbook->modules), 1, 0);

    expect($second->issues->isEmpty())->toBeTrue()
        ->and(templateModules($second))->toBe([
            'household' => ['hh_group', 'respondent_name', 'hh_size', 'n_under5', 'region', 'district', 'village', 'farm', 'location', 'photo', '__end:hh_group'],
            'assets' => ['owns_livestock', 'livestock_count'],
            'crops' => templateModules($first)['crops'],
            'livelihoods' => ['livelihoods_note', 'income'],
            'closing' => ['hh_label', 'end_note'],
        ])
        ->and(templateChoices($second))->toBe([
            ...templateChoices($first),
            'crop_use' => ['food', 'sale'],
            'income_src' => ['farm', 'trade', 'salary'],
            'yn' => ['1', '0'],
        ])
        ->and(array_map(fn (ParsedRepeat $repeat) => $repeat->path, $second->repeats))->toBe(['/crop_rep', '/crop_rep/plot_rep'])
        ->and($second->settings->values['version'])->toBe('2026020202')
        ->and($second->settings->values['form_id'])->toBe($first->settings->values['form_id'])
        ->and($hashes($second)['crops'])->toBe($hashes($first)['crops'])
        ->and($hashes($second)['closing'])->toBe($hashes($first)['closing'])
        ->and($hashes($second)['household'])->not->toBe($hashes($first)['household'])
        ->and($hashes($second)['livelihoods'])->not->toBe($hashes($first)['livelihoods']);
});
