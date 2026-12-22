<?php

/*
 * U1, F11, F15: the reader gives every sheet as plain values with its headers as typed, and answers a bad
 * file with an issue, never an exception. The file is untrusted: the limits are part of the contract.
 *
 * The first tests are the cases of the old XlsImportTest and SheetWiringTest, against the new reader.
 */

use Stats4sd\OdkLink\Core\Imports\Workbook\IssueSeverity;
use Stats4sd\OdkLink\Core\Imports\Workbook\RawHeader;
use Stats4sd\OdkLink\Core\Imports\Workbook\RawRow;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookIssue;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookReader;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

/** @return list<string> */
function readerErrorCodes(string $path, WorkbookReader $reader = new WorkbookReader): array
{
    $errors = array_filter($reader->read($path)->issues, fn (WorkbookIssue $issue): bool => $issue->isError());

    return array_values(array_map(fn (WorkbookIssue $issue): string => $issue->code, $errors));
}

/** A copy of a workbook with one part of the zip replaced. */
function workbookWithPart(string $source, string $part, Closure $change): string
{
    $path = WorkbookBuilder::temporaryPath();
    copy($source, $path);

    $zip = new ZipArchive;
    $zip->open($path);
    $zip->addFromString($part, $change((string) $zip->getFromName($part)));
    $zip->close();

    return $path;
}

it('reads the survey, choices and settings sheets of a workbook', function () {
    $raw = (new WorkbookReader)->read(workbookPath('fixtures:valid-form.xlsx'));
    $column = fn (string $sheet, int $column) => array_values(array_filter(array_map(fn (RawRow $row) => $row->cells[$column] ?? null, $raw->sheet($sheet)->rows)));

    expect($raw->issues)->toBe([])
        ->and($raw->sheetNames)->toBe(['survey', 'choices', 'settings'])
        ->and(array_keys($raw->sheets))->toBe(['survey', 'choices', 'settings'])
        ->and($column('survey', 3))->toBe(['full_name', 'age', 'consent', 'intro_note', 'hh_member', 'member_name'])
        ->and(array_values(array_unique($column('choices', 1))))->toBe(['yn'])
        ->and($raw->sheet('settings')->rows[0]->cells[2])->toBe('valid_test_form');
});

it('reads only the sheets an XLSForm has, whatever else the workbook holds', function () {
    $path = WorkbookBuilder::small()
        ->sheet('entities', [['dataset', 'label'], ['farms', '${full_name}']])
        ->sheet('notes', [['anything'], ['at all']])
        ->path();

    $raw = (new WorkbookReader)->read($path);

    expect($raw->sheetNames)->toBe(['survey', 'choices', 'settings', 'entities', 'notes'])
        ->and(array_keys($raw->sheets))->toBe(['survey', 'choices', 'settings'])
        ->and(array_map(fn (WorkbookIssue $issue) => [$issue->code, $issue->severity, $issue->params], $raw->issues))
        ->toBe([['sheet_ignored', IssueSeverity::Warning, ['sheet' => 'entities']]]);
});

it('reads a workbook that has only a survey sheet', function () {
    $raw = (new WorkbookReader)->read(WorkbookBuilder::small()->withoutSheet('choices')->withoutSheet('settings')->path());

    expect($raw->issues)->toBe([])
        ->and(array_keys($raw->sheets))->toBe(['survey']);
});

it('keeps each header as typed with its column, and matches it in lower case', function () {
    $path = WorkbookBuilder::small()
        ->sheet('survey', [
            ['module', 'type', 'name', '  Label::Espanol (es) ', null, 'bind::odk:length'],
            ['people', 'text', 'q1', 'Uno', null, 80],
        ])
        ->path();

    $headers = (new WorkbookReader)->read($path)->sheet('survey')->headers;

    expect(array_map(fn (RawHeader $header) => [$header->column, $header->letter, $header->original, $header->matched], $headers))->toBe([
        [1, 'A', 'module', 'module'],
        [2, 'B', 'type', 'type'],
        [3, 'C', 'name', 'name'],
        [4, 'D', 'Label::Espanol (es)', 'label::espanol (es)'],
        [6, 'F', 'bind::odk:length', 'bind::odk:length'],
    ]);
});

it('skips blank rows, keeps the workbook row number and leaves blank cells out', function () {
    $path = WorkbookBuilder::small()
        ->sheet('survey', [
            ['module', 'type', 'name', 'default'],
            ['people', 'text', 'q1', null],
            [null, null, null, null],
            ['  ', "\u{00A0}", '', null],
            ['people', 'integer', 'q2', 0],
        ])
        ->path();

    $rows = (new WorkbookReader)->read($path)->sheet('survey')->rows;

    expect(array_map(fn (RawRow $row) => [$row->number, $row->cells], $rows))->toBe([
        [2, [1 => 'people', 2 => 'text', 3 => 'q1']],
        [5, [1 => 'people', 2 => 'integer', 3 => 'q2', 4 => '0']],
    ]);
});

it('gives a formula as its text and never calculates it', function () {
    $path = WorkbookBuilder::small()
        ->survey([['module' => 'people', 'type' => 'calculate', 'name' => 'total', 'calculation' => '=1+1']])
        ->settings(['form_id' => 'formulas', 'version' => '=NOW()'])
        ->path();

    $raw = (new WorkbookReader)->read($path);

    expect($raw->sheet('survey')->rows[0]->cells[4])->toBe('=1+1')
        ->and($raw->sheet('survey')->rows[0]->formulas)->toBe([4])
        ->and($raw->sheet('settings')->rows[0]->cells[2])->toBe('=NOW()');
});

it('reads the real-shaped workbooks, whose sheets have hundreds of empty formatted header cells', function (string $file, int $surveyColumns) {
    $raw = (new WorkbookReader)->read(workbookPath("assets:{$file}"));

    expect($raw->issues)->toBe([])
        ->and($raw->sheet('survey')->headers)->toHaveCount($surveyColumns)
        ->and($raw->sheet('settings')->rows[0]->cells[4])->toBe('=NOW()');
})->with([
    ['odk-example-form-1.xlsx', 15],
    ['odk-example-form-2.xlsx', 15],
    ['Test Mini HOLPA Fieldwork Survey.xlsx', 18],
    ['Test Mini HOLPA Household Survey.xlsx', 15],
]);

it('answers a file that is not a workbook with file_unreadable', function (Closure $file) {
    $raw = (new WorkbookReader)->read($file());

    expect(readerErrorCodes($file()))->toBe(['file_unreadable'])
        ->and($raw->sheets)->toBe([])
        ->and($raw->isUnreadable())->toBeTrue();
})->with([
    'a text file renamed .xlsx' => [function () {
        file_put_contents($path = WorkbookBuilder::temporaryPath(), "module,type,name\npeople,text,q1\n");

        return $path;
    }],
    'an empty file' => [function () {
        file_put_contents($path = WorkbookBuilder::temporaryPath(), '');

        return $path;
    }],
    'a file that does not exist' => [fn () => sys_get_temp_dir() . '/odk-link-no-such-workbook.xlsx'],
    'a zip that is not a workbook' => [function () {
        $zip = new ZipArchive;
        $zip->open($path = WorkbookBuilder::temporaryPath(), ZipArchive::CREATE);
        $zip->addFromString('readme.txt', 'Not a workbook.');
        $zip->close();

        return $path;
    }],
    'a truncated workbook' => [function () {
        file_put_contents($path = WorkbookBuilder::temporaryPath(), substr((string) file_get_contents(workbookPath('template-v1.xlsx')), 0, 2000));

        return $path;
    }],
    'an OLE file: a password-protected workbook or an old .xls' => [function () {
        file_put_contents($path = WorkbookBuilder::temporaryPath(), "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 2048));

        return $path;
    }],
]);

it('refuses a workbook whose XML declares an entity', function () {
    $path = workbookWithPart(
        workbookPath('template-v1.xlsx'),
        'xl/worksheets/sheet1.xml',
        fn (string $xml) => preg_replace('/^(<\?xml[^>]*\?>)/', '$1<!DOCTYPE sheet [<!ENTITY secret SYSTEM "file:///etc/hostname">]>', $xml, 1),
    );

    expect(readerErrorCodes($path))->toBe(['file_unreadable']);
});

it('refuses a workbook with a part that expands beyond the limit, before loading it', function () {
    $path = workbookPath('template-v1.xlsx');

    expect(readerErrorCodes($path, new WorkbookReader(maxMemberBytes: 1024)))->toBe(['file_unreadable'])
        ->and(readerErrorCodes($path, new WorkbookReader(maxMemberBytes: 1024 * 1024)))->toBe([]);
});

it('reads a macro-enabled workbook as its cells and nothing else', function () {
    $raw = (new WorkbookReader)->read(WorkbookBuilder::small()->withMacros()->path());

    expect($raw->issues)->toBe([])
        ->and($raw->sheet('survey')->rows)->toHaveCount(3);
});

it('refuses a workbook with more rows than the limit without reading its cells', function () {
    $path = WorkbookBuilder::small()->path();

    // The small workbook has three survey rows and two choices.
    $atTheLimit = (new WorkbookReader(maxRows: 5))->read($path);
    $overTheLimit = (new WorkbookReader(maxRows: 4))->read($path);

    expect($atTheLimit->issues)->toBe([])
        ->and($overTheLimit->sheets)->toBe([])
        ->and(array_map(fn (WorkbookIssue $issue) => [$issue->code, $issue->params], $overTheLimit->issues))
        ->toBe([['too_many_rows', ['sheet' => 'survey', 'limit' => 4]]]);
});

it('counts a row far down the sheet against the limit', function () {
    $path = WorkbookEditor::open(WorkbookBuilder::small()->path())->setCell('choices', 'A500', 'yn')->save();

    expect(readerErrorCodes($path, new WorkbookReader(maxRows: 100)))->toBe(['too_many_rows']);
});

it('reports a missing survey sheet by name, with the sheet that was probably meant', function (string $sheetName, ?string $found) {
    $raw = (new WorkbookReader)->read(WorkbookBuilder::small()->renameSheet('survey', $sheetName)->path());

    expect(array_map(fn (WorkbookIssue $issue) => [$issue->code, $issue->sheet, $issue->params], $raw->issues))
        ->toBe([['sheet_missing', 'survey', ['sheet' => 'survey', 'found' => $found]]])
        ->and($raw->sheets)->toBe([]);
})->with([
    'another capitalisation' => ['Survey', 'Survey'],
    'a trailing space' => ['survey ', 'survey '],
    'another name' => ['questions', null],
]);

it('reports a survey sheet with no rows or no headers as empty', function (array $cells) {
    $raw = (new WorkbookReader)->read(WorkbookBuilder::small()->sheet('survey', $cells)->path());

    expect(array_map(fn (WorkbookIssue $issue) => [$issue->code, $issue->params], $raw->issues))->toBe([['sheet_empty', ['sheet' => 'survey']]]);
})->with([
    'headers only' => [[['module', 'type', 'name']]],
    'nothing at all' => [[]],
    'blank cells only' => [[['  ', null], [null, '']]],
]);
