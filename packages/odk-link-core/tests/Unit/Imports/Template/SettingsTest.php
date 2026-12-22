<?php

/*
 * L27 and F11: the settings sheet is the one source of the template's settings and default language, and an
 * import never touches what the workbook does not own.
 */

use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

beforeEach(fn () => prepareImports());

function importSmallWithSettings(Template $template, array $settings): Template
{
    $operation = importWorkbook($template, WorkbookBuilder::small()->settings($settings)->path());

    expect($operation->status)->toBe(OperationStatus::Succeeded, json_encode($operation->context['issues']));

    return $template->refresh();
}

it('stores the settings as authored, whatever the order of the columns', function (array $settings) {
    $template = importSmallWithSettings(Template::factory()->create(), $settings);

    expect($template->settings)->toEqualCanonicalizing(['form_title' => 'Small workbook', 'form_id' => 'small_workbook', 'version' => '1', 'default_language' => WorkbookBuilder::ENGLISH, 'instance_name' => '${full_name}'])
        ->and($template->default_language_id)->toBe(languageId('en'));
})->with([
    'the usual order' => [['form_title' => 'Small workbook', 'form_id' => 'small_workbook', 'version' => '1', 'default_language' => WorkbookBuilder::ENGLISH, 'instance_name' => '${full_name}']],
    'reversed' => [['instance_name' => '${full_name}', 'default_language' => WorkbookBuilder::ENGLISH, 'version' => '1', 'form_id' => 'small_workbook', 'form_title' => 'Small workbook']],
]);

it('stores nothing for a setting whose column is missing or whose cell is blank', function (array $settings) {
    $template = importSmallWithSettings(Template::factory()->create(), $settings);

    expect($template->settings['instance_name'] ?? null)->toBeNull()
        ->and($template->settings['form_id'])->toBe('small_workbook');
})->with([
    'no column' => [['form_title' => 'Small workbook', 'form_id' => 'small_workbook', 'default_language' => WorkbookBuilder::ENGLISH]],
    'a blank cell' => [['form_title' => 'Small workbook', 'form_id' => 'small_workbook', 'default_language' => WorkbookBuilder::ENGLISH, 'instance_name' => null]],
    'a cell of spaces' => [['form_title' => 'Small workbook', 'form_id' => 'small_workbook', 'default_language' => WorkbookBuilder::ENGLISH, 'instance_name' => '   ']],
]);

it('clears a setting and the default language when a new file no longer has them', function () {
    $template = importSmallWithSettings(Template::factory()->create(), ['form_id' => 'small_workbook', 'default_language' => WorkbookBuilder::ENGLISH, 'instance_name' => '${full_name}']);

    $template = importSmallWithSettings($template, ['form_id' => 'small_workbook']);

    expect($template->settings)->toBe(['form_id' => 'small_workbook'])
        ->and($template->default_language_id)->toBeNull();
});

it('keeps the stored settings and default language when the workbook has no settings sheet', function () {
    $template = importSmallWithSettings(Template::factory()->create(), ['form_id' => 'small_workbook', 'default_language' => WorkbookBuilder::ENGLISH, 'instance_name' => '${full_name}']);
    $settings = $template->settings;

    $operation = importWorkbook($template, WorkbookBuilder::small()->withoutSheet('settings')->path());

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and(importIssues($operation, 'settings_sheet_missing'))->toHaveCount(1)
        ->and($template->refresh()->settings)->toBe($settings)
        ->and($template->default_language_id)->toBe(languageId('en'));
});

it('never changes the title, the Central form id or the withdrawal of a template', function () {
    $template = Template::factory()->withdrawn()->create(['title' => 'Kept title']);
    $before = $template->only(['title', 'central_form_id', 'withdrawn_at', 'owner_id']);

    $template = importSmallWithSettings($template, ['form_title' => 'Another title', 'form_id' => 'another_id', 'default_language' => WorkbookBuilder::ENGLISH]);
    $template = importSmallWithSettings($template, ['form_title' => 'A third title', 'form_id' => 'third_id', 'default_language' => WorkbookBuilder::ENGLISH]);

    expect($template->only(['title', 'central_form_id', 'withdrawn_at', 'owner_id']))->toEqual($before)
        ->and($template->settings['form_id'])->toBe('third_id');
});
