<?php

/*
 * U29, D11: a language is named `Name (tag)` and must be installed. The table of section 2.6 of the C3
 * design. The parser is given the installed tags; no table is read.
 */

use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueSeverity;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedText;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookLanguage;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

/** A valid one-question workbook whose label columns and default language are the ones given. */
function workbookWithLanguages(array $surveyLabels, array $choiceLabels = [], ?string $defaultLanguage = 'English (en)'): string
{
    $builder = WorkbookBuilder::small()
        ->survey([['module' => 'people', 'type' => 'select_one yn', 'name' => 'q1', ...$surveyLabels]])
        ->choices([['list_name' => 'yn', 'name' => '1', ...($choiceLabels === [] ? $surveyLabels : $choiceLabels)]]);

    return $builder->settings(['form_id' => 'languages', ...($defaultLanguage === null ? [] : ['default_language' => $defaultLanguage])])->path();
}

it('reports the unknown language of the fixture once, with the columns of both sheets', function () {
    $issues = workbookIssues(workbookPath('malformed/unknown-language.xlsx'));
    $issue = workbookIssue($issues, 'language_unknown');

    expect($issues->codes(IssueSeverity::Error))->toBe(['language_unknown'])
        ->and($issue->params)->toBe([
            'language' => 'Zzzish',
            'tag' => 'zz-ZZ',
            'columns' => ['survey: label::Zzzish (zz-ZZ)', 'choices: label::Zzzish (zz-ZZ)'],
        ]);
});

it('takes the tag from the last parentheses and canonicalises it', function () {
    $path = workbookWithLanguages(['label::English (en)' => 'One', 'label::French - Senegal (FR-sn)' => 'Un', 'label::French (old) (fr)' => 'Un']);
    $workbook = parseWorkbook($path);

    expect(array_map(fn (WorkbookLanguage $language) => [$language->header, $language->tag, $language->name], $workbook->languages))->toBe([
        ['English (en)', 'en', 'English'],
        ['French - Senegal (FR-sn)', 'fr-SN', 'French - Senegal'],
        ['French (old) (fr)', 'fr', 'French (old)'],
    ])
        ->and(workbookErrorCodes($path))->toBe([]);
});

it('treats a regional tag as a language of its own', function () {
    $path = workbookWithLanguages(['label::French (fr)' => 'Un', 'label::French - Senegal (fr-SN)' => 'Benn'], defaultLanguage: 'French (fr)');
    $texts = parseWorkbook($path)->surveyRow('q1')->texts;

    expect(array_map(fn (ParsedText $text) => [$text->languageTag, $text->text], $texts))->toBe([['fr', 'Un'], ['fr-SN', 'Benn']])
        ->and(workbookErrorCodes($path, ['fr']))->toBe(['language_unknown']);
});

it('lists the languages in order of first appearance, survey columns before choices columns', function () {
    $path = workbookWithLanguages(['label::French (fr)' => 'Un', 'label::English (en)' => 'One'], ['label::Espanol (es)' => 'Uno', 'label::English (en)' => 'One']);

    expect(array_map(fn (WorkbookLanguage $language) => $language->tag, parseWorkbook($path)->languages))->toBe(['fr', 'en', 'es']);
});

it('refuses a language header with no tag in parentheses', function (string $header) {
    $path = workbookWithLanguages(['label::English (en)' => 'One', $header => 'Un'], ['label::English (en)' => 'Yes']);
    $issue = workbookIssue(workbookIssues($path), 'language_header_malformed');

    expect($issue->params)->toBe(['column' => $header])
        ->and($issue->sheet)->toBe('survey')
        ->and(workbookErrorCodes($path))->toBe(['language_header_malformed']);
})->with([
    'a name only' => ['hint::French'],
    'an invalid tag' => ['hint::French (not a tag)'],
    'an empty language' => ['hint::'],
    'text after the parentheses' => ['hint::French (fr) extra'],
]);

it('gives a column with no language to the default language', function () {
    $path = workbookWithLanguages(['label' => 'One', 'media::image' => 'one.png', 'hint::French (fr)' => 'Un'], defaultLanguage: 'English (en)');
    $workbook = parseWorkbook($path);

    expect(workbookErrorCodes($path))->toBe([])
        ->and(array_map(fn (ParsedText $text) => [$text->field, $text->languageTag, $text->text], $workbook->surveyRow('q1')->texts))->toBe([
            [TextField::Label, 'en', 'One'],
            [TextField::Image, 'en', 'one.png'],
            [TextField::Hint, 'fr', 'Un'],
        ])
        ->and($workbook->settings->defaultLanguageTag)->toBe('en');
});

it('reads media::image with no language beside a languaged label in the real workbooks', function () {
    $workbook = parseWorkbook(workbookPath('assets:odk-example-form-1.xlsx'));

    expect($workbook->surveyRow('coffee')->text(TextField::Image, 'en'))->toBe('coffee.png')
        ->and($workbook->issues->codes(IssueSeverity::Error))->toBe([]);
});

it('refuses columns with no language when no default language is set', function (?string $defaultLanguage, bool $withSettingsSheet) {
    $path = workbookWithLanguages(['label' => 'One', 'hint' => 'Hint'], ['label' => 'Yes'], $defaultLanguage);

    if (! $withSettingsSheet) {
        $path = WorkbookBuilder::small()
            ->survey([['module' => 'people', 'type' => 'text', 'name' => 'q1', 'label' => 'One', 'hint' => 'Hint']])
            ->choices([['list_name' => 'yn', 'name' => '1', 'label' => 'Yes']])
            ->withoutSheet('settings')
            ->path();
    }

    $issue = workbookIssue(workbookIssues($path), 'language_unspecified');

    expect($issue->params)->toBe(['columns' => ['survey: label', 'survey: hint', 'choices: label']])
        ->and(workbookErrorCodes($path))->toBe(['language_unspecified']);
})->with([
    'a blank default_language' => [null, true],
    'no settings sheet' => [null, false],
]);

it('refuses two columns that hold one field in one language', function (array $labels, array $columns) {
    $path = workbookWithLanguages($labels, ['label::English (en)' => 'Yes']);
    $issue = workbookIssue(workbookIssues($path), 'duplicate_text_column');

    expect($issue->params)->toBe(['field' => 'label', 'tag' => $columns[0], 'columns' => $columns[1]])
        ->and(workbookErrorCodes($path))->toBe(['duplicate_text_column']);
})->with([
    'two names for one tag' => [
        ['label::English (en)' => 'One', 'label::French (fr)' => 'Un', 'label::Français (fr)' => 'Un'],
        ['fr', ['label::French (fr)', 'label::Français (fr)']],
    ],
    'an unlanguaged column beside the default language' => [
        ['label' => 'One', 'label::English (en)' => 'One'],
        ['en', ['label', 'label::English (en)']],
    ],
]);

it('refuses a default language that is malformed or that no column uses', function (string $defaultLanguage) {
    $path = workbookWithLanguages(['label::English (en)' => 'One'], defaultLanguage: $defaultLanguage);
    $issue = workbookIssue(workbookIssues($path), 'default_language_unknown');

    expect($issue->params)->toBe(['value' => $defaultLanguage])
        ->and($issue->sheet)->toBe('settings')
        ->and(workbookErrorCodes($path))->toBe(['default_language_unknown'])
        ->and(parseWorkbook($path)->settings->defaultLanguageTag)->toBeNull();
})->with([
    'no tag' => ['English'],
    'a language of no column' => ['French (fr)'],
]);

it('reports a malformed default language once, not also every column that depends on it', function () {
    $path = workbookWithLanguages(['label' => 'One'], defaultLanguage: 'English');

    expect(workbookErrorCodes($path))->toBe(['default_language_unknown']);
});

it('leaves the default language empty when the settings name none', function () {
    $path = workbookWithLanguages(['label::English (en)' => 'One'], defaultLanguage: null);

    expect(workbookErrorCodes($path))->toBe([])
        ->and(parseWorkbook($path)->settings->defaultLanguageTag)->toBeNull();
});

it('writes no text for a language that is not installed', function () {
    $path = workbookWithLanguages(['label::English (en)' => 'One', 'label::French (fr)' => 'Un']);
    $workbook = parseWorkbook($path, ['en']);

    expect(array_map(fn (ParsedText $text) => $text->languageTag, $workbook->surveyRow('q1')->texts))->toBe(['en'])
        ->and(array_map(fn (WorkbookLanguage $language) => $language->tag, $workbook->languages))->toBe(['en']);
});

it('finds an installed tag whatever its capitalisation', function () {
    $path = workbookWithLanguages(['label::French - Senegal (fr-sn)' => 'Benn'], defaultLanguage: null);

    expect(workbookErrorCodes($path, ['fr-SN']))->toBe([])
        ->and(parseWorkbook($path, ['fr-SN'])->surveyRow('q1')->texts[0]->languageTag)->toBe('fr-SN');
});
