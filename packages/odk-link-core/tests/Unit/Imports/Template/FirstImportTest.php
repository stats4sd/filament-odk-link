<?php

/*
 * What a first import stores (F11, F37, and the stored half of the old survey and module import tests):
 * every cell as authored, zero as a value, and nothing invented.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

beforeEach(fn () => prepareImports());

it('stores the modules of the workbook in order, each with one template variant and its content hash', function () {
    $template = importedTemplate();
    $modules = $template->modules()->orderBy('position')->get();

    expect($modules->pluck('key')->all())->toBe(['household', 'crops', 'livelihoods', 'closing'])
        ->and($modules->pluck('owner_id')->filter()->all())->toBe([])
        ->and($modules->every(fn ($module) => $module->is_optional === false && $module->is_replaceable === false))->toBeTrue()
        ->and(DB::table('odk_module_variants')->whereIn('module_id', $modules->pluck('id'))->count())->toBe(4)
        ->and(baseModule($template, 'crops')->templateVariant->content_hash)->toBe(parseWorkbook(workbookPath('template-v1.xlsx'))->modules[1]->contentHash);
});

it('stores a default of zero as the string 0 and no default as null', function () {
    $template = importedTemplate();
    $defaults = DB::table('odk_survey_rows')->whereNotNull('default')->orderBy('id')->pluck('default', 'name')->all();

    expect($defaults)->toBe(['hh_size' => '0', 'area' => '0', 'plot_trees' => '0', 'asset_count' => '0'])
        ->and(baseRow($template, 'respondent_name')->default)->toBeNull();
});

it('maps the core columns, the path and the list of a row, and keeps a non-spec column under its header', function () {
    $template = importedTemplate();
    $row = baseRow($template, 'respondent_name');
    $district = baseRow($template, 'district');
    $plotName = baseRow($template, 'plot_name');

    expect($row->type)->toBe('text')
        ->and($row->required)->toBe('yes')
        ->and($row->path)->toBe('/hh_group')
        ->and($row->extra)->toBe([['value' => '80', 'header' => 'bind::odk:length']])
        ->and($district->type)->toBe('select_one district')
        ->and($district->choice_list_id)->toBe(baseList($template, 'district')->id)
        ->and($district->choice_filter)->toBe('region=${region}')
        ->and($plotName->path)->toBe('/crop_rep/plot_rep')
        ->and(baseRow($template, '__end:plot_rep')->type)->toBe('end_repeat')
        ->and(baseRow($template, 'village')->attachment_name)->toBe('villages.csv')
        ->and(baseRow($template, 'village')->choice_list_id)->toBeNull();
});

it('stores every authored expression and setting whole', function () {
    $template = Template::factory()->create();
    $english = WorkbookBuilder::ENGLISH;

    $path = WorkbookBuilder::make()
        ->survey([
            ['module' => 'people', 'type' => 'integer', 'name' => 'age', "label::{$english}" => 'Age', "guidance_hint::{$english}" => 'In completed years', 'required' => '${consent} = 1', 'default' => 0, 'trigger' => '${consent}', 'bind::odk:length' => 3, 'body::accuracyThreshold' => 5, 'instance::odk:entity' => 'x'],
            ['module' => 'people', 'type' => 'select_one yn', 'name' => 'consent', "label::{$english}" => 'Consent given?'],
            ['module' => 'people', 'type' => 'begin_repeat', 'name' => 'visits', "label::{$english}" => 'Visits', 'repeat_count' => 0],
            ['module' => 'people', 'type' => 'text', 'name' => 'visit_note', "label::{$english}" => 'Note'],
            ['module' => 'people', 'type' => 'end_repeat', 'name' => null],
        ])
        ->choices([
            ['list_name' => 'yn', 'name' => 1, "label::{$english}" => 'Yes'],
            ['list_name' => 'yn', 'name' => 0, "label::{$english}" => 'No'],
        ])
        ->settings(['form_title' => 'Authored', 'form_id' => 'authored_form', 'version' => '7', 'default_language' => $english, 'instance_name' => '${age}', 'style' => 'pages'])
        ->path();

    $operation = importWorkbook($template, $path);
    $age = baseRow($template, 'age');

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($age->required)->toBe('${consent} = 1')
        ->and($age->default)->toBe('0')
        ->and($age->trigger)->toBe('${consent}')
        ->and(collect($age->extra)->pluck('value', 'header')->all())->toBe(['bind::odk:length' => '3', 'body::accuracyThreshold' => '5', 'instance::odk:entity' => 'x'])
        ->and($age->texts()->where('field', 'guidance_hint')->value('text'))->toBe('In completed years')
        ->and(baseRow($template, 'visits')->repeat_count)->toBe('0')
        ->and(baseList($template, 'yn')->choices()->orderBy('position')->pluck('name')->all())->toBe(['1', '0'])
        ->and($template->refresh()->settings)->toMatchArray(['form_id' => 'authored_form', 'instance_name' => '${age}', 'style' => 'pages', 'default_language' => $english])
        ->and($template->default_language_id)->toBe(languageId('en'));
});

it('keeps the choices of a list in workbook order', function () {
    $template = importedTemplate();

    expect(baseList($template, 'district')->choices()->orderBy('position')->get()->map(fn ($choice) => "{$choice->name}/{$choice->filter_key}")->all())
        ->toBe(['upper/north', 'central/north', 'central/south', 'lower/south']);
});

it('imports a list no question uses, with a warning', function () {
    $template = Template::factory()->create();
    $operation = importWorkbook($template, workbookPath('warnings/unused-choice-list.xlsx'));

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and(importIssues($operation, 'unused_choice_list'))->toHaveCount(1)
        ->and(baseList($template, 'colours')->choices()->count())->toBeGreaterThan(0);
});

it('refuses a name with a space and stores nothing, never a rewritten name', function () {
    $template = Template::factory()->create();
    $path = WorkbookBuilder::small()->survey([
        ['module' => 'people', 'type' => 'text', 'name' => 'full name', 'label::' . WorkbookBuilder::ENGLISH => 'Name'],
    ])->path();

    $operation = importWorkbook($template, $path);

    expect($operation->failure_code)->toBe('workbook_invalid')
        ->and(importIssues($operation, 'name_invalid'))->toHaveCount(1)
        ->and(DB::table('odk_survey_rows')->count())->toBe(0);
});
