<?php

/*
 * F11: what the parser makes of a survey row. The restored cases of the old XlsformTemplateSurveyImportTest
 * are here; the stored half is the import's (C3b).
 */

use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedAttachmentReference;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedModule;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedSurveyRow;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedText;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

/** @param  list<array<string, mixed>>  $rows */
function surveyWorkbook(array $rows): string
{
    return WorkbookBuilder::small()->survey($rows)->path();
}

it('maps the core columns of a row', function () {
    $row = parseWorkbook(surveyWorkbook([
        ['module' => 'people', 'type' => 'text', 'name' => 'intro'],
        ['module' => 'people', 'type' => '  text ', 'name' => ' full_name ', 'relevant' => '${age} > 18', 'appearance' => 'multiline', 'label::English (en)' => 'Your name'],
    ]))->surveyRow('full_name');

    expect($row)->toBeInstanceOf(ParsedSurveyRow::class)
        ->and($row->sheetRow)->toBe(3)
        ->and($row->position)->toBe(2)
        ->and($row->type)->toBe('text')
        ->and($row->baseType)->toBe('text')
        ->and($row->isClosing)->toBeFalse()
        ->and($row->path)->toBe('')
        ->and($row->listName)->toBeNull()
        ->and($row->attachmentName)->toBeNull()
        ->and($row->columns)->toBe([
            'relevant' => '${age} > 18', 'constraint' => null, 'calculation' => null, 'required' => null, 'read_only' => null, 'default' => null,
            'repeat_count' => null, 'appearance' => 'multiline', 'parameters' => null, 'choice_filter' => null, 'trigger' => null,
        ])
        ->and(array_map(fn (ParsedText $text) => [$text->field, $text->languageTag, $text->text], $row->texts))->toBe([[TextField::Label, 'en', 'Your name']]);
});

it('keeps a known column out of extra and an unknown one in it', function () {
    $row = parseWorkbook(surveyWorkbook([
        ['module' => 'people', 'type' => 'text', 'name' => 'q', 'label::English (en)' => 'Q', 'read_only' => 'yes', 'body::accuracyThreshold' => 5],
    ]))->surveyRow('q');

    expect($row->columns['read_only'])->toBe('yes')
        ->and($row->extra)->toBe([['header' => 'body::accuracyThreshold', 'value' => '5']]);
});

it('names the choice list of a select or rank question', function (string $type, string $baseType, ?string $listName) {
    $row = parseWorkbook(surveyWorkbook([['module' => 'people', 'type' => $type, 'name' => 'q']]))->surveyRow('q');

    expect([$row->baseType, $row->listName, $row->type])->toBe([$baseType, $listName, $type]);
})->with([
    ['select_one yn', 'select_one', 'yn'],
    ['select_multiple yn', 'select_multiple', 'yn'],
    ['rank yn', 'rank', 'yn'],
    ['Select_One   yn', 'select_one', 'yn'],
    ['select_one yn or_other', 'select_one', 'yn'],
    ['select_one', 'select_one', null],
    ['text', 'text', null],
    ['select_one_from_file yn.csv', 'select_one_from_file', null],
]);

it('names the file of a from_file or external row, and lists it as an attachment', function () {
    $workbook = parseWorkbook(surveyWorkbook([
        ['module' => 'people', 'type' => 'select_one_from_file households.csv', 'name' => 'household'],
        ['module' => 'people', 'type' => 'select_multiple_from_file households.csv', 'name' => 'neighbours'],
        ['module' => 'people', 'type' => 'csv-external', 'name' => 'prices'],
        ['module' => 'people', 'type' => 'xml-external', 'name' => 'places'],
        ['module' => 'people', 'type' => 'note', 'name' => 'picture', 'label::English (en)' => 'Look', 'media::image::English (en)' => 'look.png', 'audio::English (en)' => 'listen.mp3'],
    ]));

    $attachmentNames = fn (string $name) => $workbook->surveyRow($name)->attachmentName;

    expect(array_map($attachmentNames, ['household', 'neighbours', 'prices', 'places', 'picture']))
        ->toBe(['households.csv', 'households.csv', 'prices.csv', 'places.xml', null])
        ->and(array_map(fn (ParsedAttachmentReference $reference) => [$reference->name, $reference->kind, $reference->referencedBy], $workbook->attachments))->toBe([
            ['households.csv', 'select_from_file', ['household', 'neighbours']],
            ['prices.csv', 'external', ['prices']],
            ['places.xml', 'external', ['places']],
            ['look.png', 'media', ['picture']],
            ['listen.mp3', 'media', ['picture']],
        ]);
});

it('finds the three attachments of the template fixture', function () {
    $attachments = parseWorkbook(workbookPath('template-v1.xlsx'))->attachments;

    expect(array_map(fn (ParsedAttachmentReference $reference) => [$reference->name, $reference->kind, $reference->referencedBy], $attachments))->toBe([
        ['villages.csv', 'select_from_file', ['village']],
        ['farms.csv', 'select_from_file', ['farm']],
        ['logo.png', 'media', ['livelihoods_note']],
    ]);
});

it('skips a row whose cells are all blank apart from the module', function () {
    $workbook = parseWorkbook(surveyWorkbook([
        ['module' => 'people', 'type' => 'text', 'name' => 'first'],
        ['module' => 'people', 'type' => null, 'name' => null],
        ['module' => 'people', 'type' => '  ', 'name' => ''],
        ['module' => 'people', 'type' => 'text', 'name' => 'second'],
    ]));

    expect(array_map(fn (ParsedSurveyRow $row) => [$row->name, $row->sheetRow, $row->position], $workbook->module('people')->rows))
        ->toBe([['first', 2, 1], ['second', 5, 2]])
        ->and(workbookErrorCodes(surveyWorkbook([
            ['module' => 'people', 'type' => 'text', 'name' => 'first'],
            ['module' => 'people', 'type' => null, 'name' => null],
        ])))->toBe([]);
});

it('keeps a row that has only a label, so the validator can refuse it', function () {
    $path = surveyWorkbook([
        ['module' => 'people', 'type' => 'text', 'name' => 'first'],
        ['module' => 'people', 'type' => null, 'name' => null, 'label::English (en)' => 'A label with no question'],
    ]);

    expect(parseWorkbook($path)->module('people')->rows)->toHaveCount(2)
        ->and(workbookErrorCodes($path))->toBe(['name_missing', 'type_missing']);
});

it('hashes a module by its content, the same for the same cells and different for any change', function () {
    $original = parseWorkbook(workbookPath('template-v1.xlsx'));
    $resaved = parseWorkbook(WorkbookEditor::open(workbookPath('template-v1.xlsx'))->save());
    $edited = parseWorkbook(WorkbookEditor::open(workbookPath('template-v1.xlsx'))->set('survey', 'hint::French (fr)', 4, 'Autre indication')->save());
    $hashes = fn ($workbook) => array_map(fn (ParsedModule $module) => $module->contentHash, $workbook->modules);

    expect($hashes($resaved))->toBe($hashes($original))
        ->and($hashes($original)[0])->toMatch('/^[0-9a-f]{64}$/')
        ->and(array_unique($hashes($original)))->toHaveCount(4)
        ->and($hashes($edited)[0])->not->toBe($hashes($original)[0])
        ->and(array_slice($hashes($edited), 1))->toBe(array_slice($hashes($original), 1));
});

it('hashes a module the same whatever the order of its text columns', function () {
    $rows = fn (array $labels) => [['module' => 'people', 'type' => 'text', 'name' => 'q', ...$labels]];
    $first = parseWorkbook(surveyWorkbook($rows(['label::English (en)' => 'One', 'label::French (fr)' => 'Un'])));
    $second = parseWorkbook(surveyWorkbook($rows(['label::French (fr)' => 'Un', 'label::English (en)' => 'One'])));

    expect($second->module('people')->contentHash)->toBe($first->module('people')->contentHash);
});
