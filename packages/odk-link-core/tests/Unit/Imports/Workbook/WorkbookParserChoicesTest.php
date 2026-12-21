<?php

/*
 * L18, F37, L03: lists and choices as the parser reads them. The restored cases of the old
 * XlsformTemplateChoiceListImportTest are the first two.
 */

use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedChoice;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedChoiceList;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedText;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

it('names no list for a row that is not a select', function () {
    $workbook = parseWorkbook(WorkbookBuilder::small()->path());

    expect($workbook->surveyRow('full_name')->listName)->toBeNull()
        ->and($workbook->surveyRow('age')->listName)->toBeNull();
});

it('builds one list for a select_one row, named by the type, and marks it used', function () {
    $workbook = parseWorkbook(WorkbookBuilder::small()->path());
    $list = $workbook->choiceList('yn');

    expect($workbook->surveyRow('consent')->listName)->toBe('yn')
        ->and($workbook->choiceLists)->toHaveCount(1)
        ->and($list)->toBeInstanceOf(ParsedChoiceList::class)
        ->and($list->used)->toBeTrue()
        ->and($list->extraFields)->toBe([])
        ->and(array_map(fn (ParsedChoice $choice) => [$choice->name, $choice->position, $choice->sheetRow, $choice->filterKey], $list->choices))
        ->toBe([['1', 1, 2, ''], ['0', 2, 3, '']]);
});

it('builds a list once however many questions and modules use it', function () {
    $path = WorkbookBuilder::small()
        ->survey([
            ['module' => 'people', 'type' => 'select_one yn', 'name' => 'consent'],
            ['module' => 'household', 'type' => 'select_multiple yn', 'name' => 'again'],
        ])
        ->path();

    expect(parseWorkbook($path)->choiceLists)->toHaveCount(1);
});

it('keeps the lists and their choices in workbook order, a list gathered from wherever its rows are', function () {
    $path = WorkbookBuilder::small()
        ->choices([
            ['list_name' => 'yn', 'name' => 'yes', 'label::English (en)' => 'Yes'],
            ['list_name' => 'colours', 'name' => 'red', 'label::English (en)' => 'Red'],
            ['list_name' => 'yn', 'name' => 'no', 'label::English (en)' => 'No'],
            [],
            ['list_name' => 'colours', 'name' => 'blue', 'label::English (en)' => 'Blue'],
        ])
        ->path();

    $lists = parseWorkbook($path)->choiceLists;

    expect(array_map(fn (ParsedChoiceList $list) => [$list->listName, $list->used, array_map(fn (ParsedChoice $choice) => [$choice->name, $choice->position, $choice->sheetRow], $list->choices)], $lists))->toBe([
        ['yn', true, [['yes', 1, 2], ['no', 2, 4]]],
        ['colours', false, [['red', 1, 3], ['blue', 2, 6]]],
    ]);
});

it('reads the text of a choice by language and its other columns as extra', function () {
    $list = parseWorkbook(workbookPath('template-v1.xlsx'))->choiceList('district');
    $central = $list->choices[1];

    expect($list->extraFields)->toBe(['region'])
        ->and($central->name)->toBe('central')
        ->and($central->extra)->toBe([['header' => 'region', 'value' => 'north']])
        ->and(array_map(fn (ParsedText $text) => [$text->field, $text->languageTag, $text->text], $central->texts))->toBe([
            [TextField::Label, 'en', 'Central (north)'],
            [TextField::Label, 'fr', 'Centre (nord)'],
            [TextField::Label, 'fr-SN', 'Centre (nord)'],
        ]);
});

it('lists as extra fields of a list only the columns that have a value on one of its choices', function () {
    $lists = parseWorkbook(workbookPath('template-v1.xlsx'))->choiceLists;

    expect(array_map(fn (ParsedChoiceList $list) => [$list->listName, $list->extraFields], $lists))->toBe([
        ['region', []], ['district', ['region']], ['crop_list', []], ['crop_use', []], ['income_src', []],
    ]);
});

it('accepts "list name" for list_name and a media column on a choice', function () {
    $path = WorkbookBuilder::small()
        ->sheet('choices', [
            ['list name', 'name', 'label::English (en)', 'media::image::English (en)'],
            ['yn', 'yes', 'Yes', 'tick.png'],
        ])
        ->path();

    $workbook = parseWorkbook($path);

    expect($workbook->choiceList('yn')->choices[0]->texts[1]->field)->toBe(TextField::Image)
        ->and($workbook->attachments[0]->name)->toBe('tick.png')
        ->and($workbook->attachments[0]->referencedBy)->toBe(['yn/yes'])
        ->and(workbookErrorCodes($path))->toBe([]);
});

it('reads a workbook with no choices sheet when no question needs a list', function () {
    $path = WorkbookBuilder::small()
        ->survey([['module' => 'people', 'type' => 'text', 'name' => 'q', 'label::English (en)' => 'Q']])
        ->withoutSheet('choices')
        ->path();

    expect(parseWorkbook($path)->choiceLists)->toBe([])
        ->and(workbookIssues($path)->all())->toBe([]);
});
