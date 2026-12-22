<?php

/*
 * U29, F37, L65: every problem of a workbook is reported, each by its own code, and none stops the others
 * from being found. Each malformed fixture has exactly one fault and returns exactly its code.
 *
 * The or_other case is the old XlsformValidationHelper::validateTypeOrOther test, against the validator.
 */

use Stats4sd\OdkLink\Core\Imports\Workbook\IssueCode;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueSeverity;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookIssue;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

it('returns exactly the code of each malformed fixture', function (string $file, string $code, array $params) {
    $issues = workbookIssues(workbookPath("malformed/{$file}.xlsx"));
    $errors = $issues->errors();

    expect($issues->codes(IssueSeverity::Error))->toBe([$code])
        ->and($errors)->toHaveCount(1)
        ->and($errors[0]->params)->toBe($params)
        ->and($errors[0]->severity)->toBe(IssueSeverity::Error);
})->with([
    ['duplicate-question-names', 'duplicate_question_name', ['name' => 'age', 'rows' => [3, 5]]],
    ['unbalanced-group', 'unclosed_begin', ['name' => 'person', 'type' => 'begin_group']],
    ['unbalanced-repeat', 'unbalanced_end', ['type' => 'end_repeat']],
    ['missing-choice-list', 'choice_list_missing', ['name' => 'favourite_colour', 'list' => 'colours']],
    ['duplicate-choices', 'duplicate_choice', ['list' => 'yn', 'name' => '1', 'filter' => '', 'rows' => [2, 4]]],
    ['or-other', 'or_other_unsupported', ['name' => 'consent']],
    ['unknown-language', 'language_unknown', ['language' => 'Zzzish', 'tag' => 'zz-ZZ', 'columns' => ['survey: label::Zzzish (zz-ZZ)', 'choices: label::Zzzish (zz-ZZ)']]],
    ['missing-module-key', 'module_missing', ['rows' => [3, 4]]],
]);

it('finds no problem in a valid workbook', function (string $file) {
    expect(workbookIssues(workbookPath($file))->all())->toBe([]);
})->with(['template-v1.xlsx', 'template-v2.xlsx']);

it('finds no or_other question in a valid workbook', function () {
    expect(workbookIssues(workbookPath('fixtures:valid-form.xlsx'))->has(IssueCode::OrOtherUnsupported))->toBeFalse();
});

it('reports all eight problems of one workbook together', function () {
    $path = WorkbookBuilder::small()
        ->survey([
            ['module' => 'people', 'type' => 'text', 'name' => 'full_name', 'label::English (en)' => 'Name', 'label::Zzzish (zz-ZZ)' => 'Zname'],
            ['module' => 'people', 'type' => 'integer', 'name' => 'age', 'label::English (en)' => 'Age'],
            ['module' => 'people', 'type' => 'integer', 'name' => 'age', 'label::English (en)' => 'Age again'],
            ['module' => 'people', 'type' => 'end_repeat'],
            ['module' => 'people', 'type' => 'select_one yn or_other', 'name' => 'consent', 'label::English (en)' => 'Consent given?'],
            ['module' => 'people', 'type' => 'select_one colours', 'name' => 'colour', 'label::English (en)' => 'Colour'],
            ['module' => null, 'type' => 'text', 'name' => 'homeless', 'label::English (en)' => 'No module'],
            ['module' => 'people', 'type' => 'begin_group', 'name' => 'never_closed', 'label::English (en)' => 'Group'],
        ])
        ->choices([
            ['list_name' => 'yn', 'name' => 1, 'label::English (en)' => 'Yes'],
            ['list_name' => 'yn', 'name' => 0, 'label::English (en)' => 'No'],
            ['list_name' => 'yn', 'name' => 1, 'label::English (en)' => 'Yes, again'],
        ])
        ->path();

    expect(workbookErrorCodes($path))->toBe([
        'choice_list_missing', 'duplicate_choice', 'duplicate_question_name', 'language_unknown',
        'module_missing', 'or_other_unsupported', 'unbalanced_end', 'unclosed_begin',
    ]);
});

it('warns about a list no question uses and still reads it', function () {
    $path = workbookPath('warnings/unused-choice-list.xlsx');
    $issues = workbookIssues($path);
    $issue = workbookIssue($issues, 'unused_choice_list');

    expect($issues->codes())->toBe(['unused_choice_list'])
        ->and($issues->hasErrors())->toBeFalse()
        ->and($issue->severity)->toBe(IssueSeverity::Warning)
        ->and($issue->params)->toBe(['list' => 'colours', 'rows' => [4, 5]])
        ->and(array_map(fn ($choice) => $choice->name, parseWorkbook($path)->choiceList('colours')->choices))->toBe(['red', 'blue'])
        ->and(parseWorkbook($path)->choiceList('colours')->used)->toBeFalse();
});

it('refuses a select with no list and a from_file with no file', function () {
    $path = WorkbookBuilder::small()
        ->survey([
            ['module' => 'people', 'type' => 'select_one', 'name' => 'listless', 'label::English (en)' => 'L'],
            ['module' => 'people', 'type' => 'select_one_from_file', 'name' => 'fileless', 'label::English (en)' => 'F'],
            ['module' => 'people', 'type' => 'select_one yn', 'name' => 'fine', 'label::English (en)' => 'Fine'],
        ])
        ->path();

    $issues = workbookIssues($path);

    expect($issues->codes(IssueSeverity::Error))->toBe(['file_name_missing', 'select_without_list'])
        ->and(workbookIssue($issues, 'select_without_list')->params)->toBe(['name' => 'listless'])
        ->and(workbookIssue($issues, 'file_name_missing')->params)->toBe(['name' => 'fileless']);
});

it('refuses or_other on every kind of select', function (string $type) {
    $path = WorkbookBuilder::small()->survey([['module' => 'people', 'type' => $type, 'name' => 'q', 'label::English (en)' => 'Q']])->path();

    expect(workbookErrorCodes($path))->toBe(['or_other_unsupported']);
})->with(['select_one yn or_other', 'select_multiple yn or_other', 'select_one yn OR_OTHER']);

it('accepts a list or a question whose name merely contains or_other', function () {
    $path = WorkbookBuilder::small()
        ->survey([['module' => 'people', 'type' => 'select_one yn_or_other', 'name' => 'or_other', 'label::English (en)' => 'Q']])
        ->choices([['list_name' => 'yn_or_other', 'name' => 'yes', 'label::English (en)' => 'Yes']])
        ->path();

    expect(workbookIssues($path)->all())->toBe([]);
});

it('refuses choices with no list name or no name, each as one issue', function () {
    $path = WorkbookBuilder::small()
        ->choices([
            ['list_name' => 'yn', 'name' => 'yes', 'label::English (en)' => 'Yes'],
            ['list_name' => null, 'name' => 'lost', 'label::English (en)' => 'Lost'],
            ['list_name' => 'yn', 'name' => null, 'label::English (en)' => 'Nameless'],
            ['list_name' => '  ', 'name' => 'lost_too', 'label::English (en)' => 'Lost too'],
            ['list_name' => 'yn', 'name' => null, 'label::English (en)' => 'Nameless too'],
        ])
        ->path();

    $issues = workbookIssues($path);

    expect($issues->codes(IssueSeverity::Error))->toBe(['choice_list_name_missing', 'choice_name_missing'])
        ->and(workbookIssue($issues, 'choice_list_name_missing')->params)->toBe(['rows' => [3, 5]])
        ->and(workbookIssue($issues, 'choice_name_missing')->params)->toBe(['list' => 'yn', 'rows' => [4, 6]]);
});

it('does not report every select when the choices sheet itself cannot be read', function () {
    $path = WorkbookBuilder::small()->sheet('choices', [['name', 'label::English (en)'], ['1', 'Yes']])->path();

    expect(workbookErrorCodes($path))->toBe(['column_missing']);
});

it('refuses a list name or a choice name longer than its column', function () {
    $long = str_repeat('x', 256);
    $path = WorkbookBuilder::small()
        ->survey([['module' => 'people', 'type' => "select_one {$long}", 'name' => 'q', 'label::English (en)' => 'Q']])
        ->choices([['list_name' => $long, 'name' => $long, 'label::English (en)' => 'Long']])
        ->path();

    $tooLong = array_values(array_filter(workbookIssues($path)->all(), fn (WorkbookIssue $issue) => $issue->code === 'value_too_long'));

    expect(array_map(fn (WorkbookIssue $issue) => [$issue->params['what'], $issue->params['limit']], $tooLong))->toBe([['list_name', 255], ['choice', 255]]);
});

it('warns about a question with no label and no hint, but not about one that shows nothing', function () {
    $row = fn (string $type, ?string $name, array $cells = []) => ['module' => 'people', 'type' => $type, 'name' => $name, ...$cells];
    $path = WorkbookBuilder::small()
        ->survey([
            $row('text', 'labelled', ['label::English (en)' => 'Labelled']),
            $row('text', 'hinted', ['hint::English (en)' => 'Only a hint']),
            $row('text', 'bare'),
            $row('calculate', 'computed', ['calculation' => '1 + 1']),
            $row('start', 'started'),
            $row('begin_group', 'grouped'),
            $row('end_group', null),
        ])
        ->path();

    $issues = workbookIssues($path);
    $issue = workbookIssue($issues, 'label_missing');

    expect($issue->params)->toBe(['name' => 'bare'])
        ->and($issue->severity)->toBe(IssueSeverity::Warning)
        ->and($issues->hasErrors())->toBeFalse();
});

it('warns about a choice with no label', function () {
    $path = WorkbookBuilder::small()
        ->choices([
            ['list_name' => 'yn', 'name' => 'yes', 'label::English (en)' => 'Yes'],
            ['list_name' => 'yn', 'name' => 'no', 'label::English (en)' => null],
        ])
        ->path();

    $issues = workbookIssues($path);

    expect(workbookIssue($issues, 'choice_label_missing')->params)->toBe(['list' => 'yn', 'name' => 'no'])
        ->and($issues->hasErrors())->toBeFalse();
});

it('warns once per language about the items labelled in another language only, naming the first twenty', function () {
    $questions = array_map(
        fn (int $number) => ['module' => 'people', 'type' => 'text', 'name' => "q{$number}", 'label::English (en)' => "Question {$number}", 'label::French (fr)' => $number === 1 ? 'Question un' : null],
        range(1, 25),
    );
    $path = WorkbookBuilder::small()
        ->survey($questions)
        ->choices([['list_name' => 'yn', 'name' => 'yes', 'label::English (en)' => 'Yes', 'label::French (fr)' => null]])
        ->path();

    $issue = workbookIssue(workbookIssues($path), 'label_missing_in_language');

    expect($issue->severity)->toBe(IssueSeverity::Warning)
        ->and($issue->params['tag'])->toBe('fr')
        ->and($issue->params['count'])->toBe(25)
        ->and($issue->params['names'])->toBe(array_map(fn (int $number) => "q{$number}", range(2, 21)));
});
