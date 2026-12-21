<?php

/*
 * Section 8 and U27, as decided for C3: no real ODK Central client exists before C5, so the shipped checker
 * never answers and an import goes on with a recorded warning. The contract is exercised with a double: a
 * checker that answers decides the import, and its issues stay apart from the local ones.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Stats4sd\OdkLink\Core\Central\UnavailableWorkbookChecker;
use Stats4sd\OdkLink\Core\Central\WorkbookChecker;
use Stats4sd\OdkLink\Core\Central\WorkbookCheckStatus;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Support\Central\FakeCentralWorkbookChecker;

beforeEach(fn () => prepareImports());

it('ships a checker that never answers and makes no request', function () {
    Http::fake();

    $result = app(WorkbookChecker::class)->check(Template::factory()->create(), workbookPath('template-v1.xlsx'));

    expect(app(WorkbookChecker::class))->toBeInstanceOf(UnavailableWorkbookChecker::class)
        ->and($result->status)->toBe(WorkbookCheckStatus::NotConfigured)
        ->and($result->status->answered())->toBeFalse()
        ->and($result->issues)->toBe([]);

    Http::assertNothingSent();
});

it('imports with a recorded warning while no checker can answer', function (Closure $arrange, string $reason) {
    $arrange();

    $template = importedTemplate();
    $operation = $template->operations()->firstOrFail();
    $skipped = importIssues($operation, 'central_check_skipped');

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($skipped)->toHaveCount(1)
        ->and($skipped[0]->isError())->toBeFalse()
        ->and($skipped[0]->source->value)->toBe('central')
        ->and($skipped[0]->params)->toBe(['reason' => $reason])
        ->and($operation->context['report']['central_checked'])->toBeFalse();
})->with([
    'the shipped checker' => [fn () => null, 'not_configured'],
    'a checker whose server cannot be reached' => [fn () => FakeCentralWorkbookChecker::install()->unavailable(), 'unavailable'],
]);

it('asks an available checker once, outside any write, with the stored workbook', function () {
    $checker = FakeCentralWorkbookChecker::install();
    $baseLevel = DB::transactionLevel();

    $template = importedTemplate();
    $operation = $template->operations()->firstOrFail();

    expect($checker->calls)->toHaveCount(1)
        ->and($checker->calls[0]['template'])->toBe($template->id)
        ->and($checker->calls[0]['checksum'])->toBe($template->currentRevision->checksum)
        ->and($checker->levels)->toBe([$baseLevel])
        ->and($operation->context['report']['central_checked'])->toBeTrue()
        ->and(importIssues($operation, 'central_check_skipped'))->toBe([]);
});

it('keeps a warning from ODK Central apart from the local ones, and imports', function () {
    FakeCentralWorkbookChecker::install()->passingWithWarning('The form has no instance name.');

    $operation = importedTemplate()->operations()->firstOrFail();
    $central = importIssues($operation, 'central_warning');

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($central)->toHaveCount(1)
        ->and($central[0]->source->value)->toBe('central')
        ->and($central[0]->params['message'])->toBe('The form has no instance name.')
        ->and(collect(importIssues($operation, 'attachment_unlinked'))->every(fn ($issue) => $issue->source->value === 'local'))->toBeTrue();
});

it('fails the import when ODK Central rejects the workbook, with its issues kept apart and its answer on the run', function () {
    $template = importedTemplate();
    $before = contentSnapshot();
    FakeCentralWorkbookChecker::install()->rejecting('The form could not be converted: unknown function.');

    $operation = importWorkbook($template, workbookPath('template-v2.xlsx'));
    $central = importIssues($operation, 'central_error');

    expect($operation->status)->toBe(OperationStatus::Failed)
        ->and($operation->failure_code)->toBe('workbook_rejected_by_central')
        ->and($central)->toHaveCount(1)
        ->and($central[0]->source->value)->toBe('central')
        ->and($central[0]->isError())->toBeTrue()
        ->and($operation->counts)->toMatchArray(['errors' => 1])
        ->and(collect(importIssues($operation))->where('source.value', 'local')->filter->isError()->all())->toBe([])
        ->and($operation->errors[0]['central'] ?? null)->toMatchArray(['status' => 400, 'code' => '400.15'])
        ->and((new OperationFailure('workbook_rejected_by_central'))->message())->toBe('ODK Central did not accept the workbook. The template is unchanged.')
        ->and(contentSnapshot())->toBe($before);
});

it('does not ask ODK Central about a workbook that fails the local checks', function () {
    $checker = FakeCentralWorkbookChecker::install();

    $operation = importWorkbook(Template::factory()->create(), workbookPath('malformed/unbalanced-group.xlsx'));

    expect($operation->failure_code)->toBe('workbook_invalid')
        ->and($checker->calls)->toBe([]);
});

it('does not ask ODK Central about an upload identical to the current revision', function () {
    $template = importedTemplate();
    $checker = FakeCentralWorkbookChecker::install();

    importWorkbook($template, workbookPath('template-v1.xlsx'));

    expect($checker->calls)->toBe([]);
});
