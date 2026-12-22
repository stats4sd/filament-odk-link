<?php

/*
 * L16, F1: the cascade filter of a choice, which lets one name sit under two parents. Section 2.8 of the C3
 * design: a filter field is an extra column that a `choice_filter` of a question using the list names.
 */

use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedChoice;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

/** @return array<string, list<string>>  `list/name` => the filter keys of the choices of that name. */
function filterKeys(string $path, string $list): array
{
    $keys = [];

    foreach (parseWorkbook($path)->choiceList($list)->choices as $choice) {
        $keys[$choice->name][] = $choice->filterKey;
    }

    return $keys;
}

/** A list `district` with a `region` and a `zone` column, used by a question with this choice_filter. */
function cascadeWorkbook(?string $choiceFilter, array $choices): string
{
    return WorkbookBuilder::small()
        ->survey([['module' => 'people', 'type' => 'select_one district', 'name' => 'district', 'label::English (en)' => 'District', 'choice_filter' => $choiceFilter]])
        ->choices(array_map(fn (array $choice) => ['list_name' => 'district', 'label::English (en)' => 'A district', 'region' => null, 'zone' => null, ...$choice], $choices))
        ->path();
}

it('keys the districts of the template fixture by their region and every other choice by nothing', function () {
    $workbook = parseWorkbook(workbookPath('template-v1.xlsx'));

    expect($workbook->choiceList('district')->filterFields)->toBe(['region'])
        ->and(filterKeys(workbookPath('template-v1.xlsx'), 'district'))->toBe(['upper' => ['north'], 'central' => ['north', 'south'], 'lower' => ['south']])
        ->and(workbookErrorCodes(workbookPath('template-v1.xlsx')))->toBe([]);

    foreach (['region', 'crop_list', 'crop_use', 'income_src'] as $list) {
        expect($workbook->choiceList($list)->filterFields)->toBe([])
            ->and(array_unique(array_map(fn (ParsedChoice $choice) => $choice->filterKey, $workbook->choiceList($list)->choices)))->toBe(['']);
    }
});

it('keeps the filter column in extra as well', function () {
    $choice = parseWorkbook(workbookPath('template-v1.xlsx'))->choiceList('district')->choices[0];

    expect($choice->filterKey)->toBe('north')
        ->and($choice->extra)->toBe([['header' => 'region', 'value' => 'north']]);
});

it('takes as filter fields only the columns a choice_filter names outside ${}', function (?string $choiceFilter, array $filterFields, string $key) {
    $path = cascadeWorkbook($choiceFilter, [['name' => 'a', 'region' => 'north', 'zone' => 'z1']]);
    $list = parseWorkbook($path)->choiceList('district');

    expect($list->extraFields)->toBe(['region', 'zone'])
        ->and($list->filterFields)->toBe($filterFields)
        ->and($list->choices[0]->filterKey)->toBe($key);
})->with([
    'one column' => ['region=${region}', ['region'], 'north'],
    'two columns, joined in column order' => ['zone = ${zone} and region = ${region}', ['region', 'zone'], 'north|z1'],
    'no choice_filter' => [null, [], ''],
    'the column only inside ${}' => ['filter=${region}', [], ''],
    'the column only as part of a longer word' => ['subregion=${x} or region_code=${y}', [], ''],
    'inside a function call' => ['selected(${picked}, zone)', ['zone'], 'z1'],
]);

it('counts a blank filter cell as an empty part, and no part at all as no key', function () {
    $path = cascadeWorkbook('region=${r} and zone=${z}', [
        ['name' => 'both', 'region' => 'north', 'zone' => 'z1'],
        ['name' => 'first', 'region' => 'north'],
        ['name' => 'second', 'zone' => 'z1'],
        ['name' => 'neither'],
    ]);

    expect(filterKeys($path, 'district'))->toBe(['both' => ['north|z1'], 'first' => ['north|'], 'second' => ['|z1'], 'neither' => ['']]);
});

it('accepts one name under two filter values and refuses it twice under one', function () {
    $twoParents = cascadeWorkbook('region=${region}', [['name' => 'central', 'region' => 'north'], ['name' => 'central', 'region' => 'south']]);
    $oneParent = cascadeWorkbook('region=${region}', [['name' => 'central', 'region' => 'north'], ['name' => 'central', 'region' => 'north']]);
    $noFilter = cascadeWorkbook(null, [['name' => 'central', 'region' => 'north'], ['name' => 'central', 'region' => 'south']]);

    expect(workbookErrorCodes($twoParents))->toBe([])
        ->and(workbookErrorCodes($oneParent))->toBe(['duplicate_choice'])
        ->and(workbookIssue(workbookIssues($oneParent), 'duplicate_choice')->params)->toBe(['list' => 'district', 'name' => 'central', 'filter' => 'north', 'rows' => [2, 3]])
        ->and(workbookErrorCodes($noFilter))->toBe(['duplicate_choice']);
});

it('refuses a filter key longer than the column that stores it', function () {
    $path = cascadeWorkbook('region=${region}', [['name' => 'a', 'region' => str_repeat('n', 256)]]);
    $issue = workbookIssue(workbookIssues($path), 'value_too_long');

    expect($issue->params)->toBe(['what' => 'filter_key', 'value' => str_repeat('n', 60), 'limit' => 255]);
});
