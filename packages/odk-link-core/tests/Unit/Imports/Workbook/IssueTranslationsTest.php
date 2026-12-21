<?php

/*
 * An issue travels as a code with parameters and is shown as a translated sentence. Every code has its
 * sentence, and every sentence only names parameters the code carries.
 */

use Stats4sd\OdkLink\Core\Exceptions\InvalidWorkbookUpload;
use Stats4sd\OdkLink\Core\Exceptions\ModuleSettingsRefused;
use Stats4sd\OdkLink\Core\Exceptions\TemplateNotAvailable;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueBag;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueCode;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueSeverity;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueSource;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookIssue;

it('has a sentence for every issue code, and no sentence for a code that does not exist', function () {
    $translated = array_keys(trans('odk-link::import.issues'));
    $expected = [...array_map(fn (IssueCode $code) => $code->value, IssueCode::cases()), 'unknown'];

    sort($translated);
    sort($expected);

    expect($translated)->toBe($expected);

    foreach (IssueCode::cases() as $code) {
        expect($code->issue()->message())->not->toBe(trans('odk-link::import.issues.unknown'), $code->value);
    }
});

it('uses every code that src raises as a case of IssueCode, never a bare string', function () {
    $sources = '';

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 4) . '/src')) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $sources .= file_get_contents($file->getPathname());
        }
    }

    expect($sources)->not->toMatch('/new WorkbookIssue\(\s*[\'"]/');

    preg_match_all('/IssueCode::([A-Za-z]+)->issue\(/', $sources, $found);

    foreach (array_unique($found[1]) as $case) {
        expect(defined(IssueCode::class . "::{$case}"))->toBeTrue($case);
    }
});

it('has a sentence for every reason an upload is refused', function (string $reason) {
    $exception = InvalidWorkbookUpload::because($reason, ['max' => 10240]);

    expect($exception->reason())->toBe($reason)
        ->and($exception->getMessage())->not->toContain('odk-link::')
        ->and($exception->getMessage())->not->toContain(':max');
})->with([InvalidWorkbookUpload::MISSING, InvalidWorkbookUpload::NOT_XLSX, InvalidWorkbookUpload::TOO_LARGE, InvalidWorkbookUpload::EMPTY]);

it('writes the parameters into the sentence, a list joined with commas', function () {
    $issue = IssueCode::DuplicateQuestionName->issue('survey', 4, 'name', ['name' => 'age', 'rows' => [3, 4]]);

    expect($issue->message())->toBe('The name "age" is used more than once (rows 3, 4). Names are unique in the whole workbook.');
});

it('leaves no placeholder in the sentence of an issue the workbook checks raise', function () {
    $paths = [
        ...glob(workbookPath('malformed/*.xlsx')),
        workbookPath('warnings/unused-choice-list.xlsx'),
        workbookPath('assets:odk-example-form-2.xlsx'),
        workbookPath('fixtures:valid-form.xlsx'),
    ];

    foreach ($paths as $path) {
        foreach (workbookIssues($path, ['en'])->all() as $issue) {
            expect($issue->message())->not->toMatch('/:[a-z_]+\b/', "{$issue->code}: {$issue->message()}");
        }
    }
});

it('falls back to the general sentence for a code this version does not know', function () {
    $issue = new WorkbookIssue('from_a_newer_version', IssueSeverity::Error);

    expect($issue->message())->toBe(trans('odk-link::import.issues.unknown'));
});

it('gives each code its severity and source', function () {
    expect(IssueCode::ModuleMissing->issue()->severity)->toBe(IssueSeverity::Error)
        ->and(IssueCode::UnusedChoiceList->issue()->severity)->toBe(IssueSeverity::Warning)
        ->and(IssueCode::ModuleMissing->issue()->source)->toBe(IssueSource::Local)
        ->and(IssueCode::CentralError->issue()->source)->toBe(IssueSource::Central)
        ->and(IssueCode::CentralError->issue()->severity)->toBe(IssueSeverity::Error)
        ->and(IssueCode::CentralWarning->issue()->severity)->toBe(IssueSeverity::Warning);
});

it('survives being stored as an array and read back', function () {
    $issue = IssueCode::DuplicateChoice->issue('choices', 4, 'name', ['list' => 'yn', 'name' => '1', 'filter' => '', 'rows' => [2, 4]]);
    $stored = json_decode(json_encode($issue->toArray()), true);

    expect($issue->toArray())->toBe([
        'code' => 'duplicate_choice', 'severity' => 'error', 'source' => 'local', 'sheet' => 'choices', 'row' => 4, 'column' => 'name',
        'params' => ['list' => 'yn', 'name' => '1', 'filter' => '', 'rows' => [2, 4]],
    ])
        ->and(WorkbookIssue::fromArray($stored))->toEqual($issue)
        ->and(WorkbookIssue::fromArray(['code' => 'central_warning', 'severity' => 'warning', 'source' => 'central'])->toArray())
        ->toBe(['code' => 'central_warning', 'severity' => 'warning', 'source' => 'central', 'sheet' => null, 'row' => null, 'column' => null, 'params' => []]);
});

it('reads a stored issue with an unknown severity as an error, never as nothing', function () {
    expect(WorkbookIssue::fromArray(['code' => 'x', 'severity' => 'fatal'])->severity)->toBe(IssueSeverity::Error);
});

it('orders a bag by sheet, row and code, whole-file issues first, and separates errors from warnings', function () {
    $bag = (new IssueBag)
        ->add(IssueCode::DuplicateChoice->issue('choices', 2))
        ->add(IssueCode::UnusedChoiceList->issue('choices', 2))
        ->add(IssueCode::NameMissing->issue('survey', 9))
        ->merge([IssueCode::DefaultLanguageUnknown->issue('settings', 2), IssueCode::LabelMissing->issue('survey', 3)])
        ->merge(new IssueBag([IssueCode::LanguageUnknown->issue()]));

    $codes = fn (array $issues) => array_map(fn (WorkbookIssue $issue) => $issue->code, $issues);

    expect($codes($bag->all()))->toBe(['language_unknown', 'label_missing', 'name_missing', 'duplicate_choice', 'unused_choice_list', 'default_language_unknown'])
        ->and($codes($bag->errors()))->toBe(['language_unknown', 'name_missing', 'duplicate_choice', 'default_language_unknown'])
        ->and($codes($bag->warnings()))->toBe(['label_missing', 'unused_choice_list'])
        ->and($bag->hasErrors())->toBeTrue()
        ->and((new IssueBag([IssueCode::LabelMissing->issue()]))->hasErrors())->toBeFalse()
        ->and((new IssueBag)->isEmpty())->toBeTrue();
});

it('has a sentence for every reason a template or a module setting is refused, and none that names no reason', function () {
    $reasons = [
        TemplateNotAvailable::WITHDRAWN => TemplateNotAvailable::because(TemplateNotAvailable::WITHDRAWN),
        TemplateNotAvailable::NOT_IMPORTED => TemplateNotAvailable::because(TemplateNotAvailable::NOT_IMPORTED),
        TemplateNotAvailable::NOT_ELIGIBLE => TemplateNotAvailable::because(TemplateNotAvailable::NOT_ELIGIBLE),
        ModuleSettingsRefused::OWNER_MODULE => ModuleSettingsRefused::because(ModuleSettingsRefused::OWNER_MODULE),
        ModuleSettingsRefused::REPLACEMENTS_EXIST => ModuleSettingsRefused::because(ModuleSettingsRefused::REPLACEMENTS_EXIST, [4]),
    ];

    expect(array_keys(trans('odk-link::import.refusals')))->toEqualCanonicalizing(array_keys($reasons));

    foreach ($reasons as $reason => $refusal) {
        expect($refusal->reason())->toBe($reason)
            ->and($refusal->getMessage())->not->toContain('odk-link::', ':count', '|');
    }

    expect($reasons[ModuleSettingsRefused::REPLACEMENTS_EXIST]->getMessage())->toBe('One owner has replaced this module, so it must stay replaceable.');
});
