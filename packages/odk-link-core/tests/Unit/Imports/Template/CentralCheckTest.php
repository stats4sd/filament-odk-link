<?php

/*
 * Section 8 and U27: what an import does with the answer of ODK Central's check. The contract is exercised
 * with the scripted checker: a checker that answers decides the import, and its issues stay apart from the
 * local ones. A check that did not answer fails the import (C5): that is in `Unit/Jobs/ImportTemplateJobTest`,
 * and the shipped checker is in `Unit/Central/CentralWorkbookCheckerTest`.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Support\Central\FakeCentralWorkbookChecker;

beforeEach(fn () => prepareImports());

it('asks an available checker once, outside any write, with the stored workbook', function () {
    $checker = FakeCentralWorkbookChecker::install();
    $baseLevel = DB::transactionLevel();

    $template = importedTemplate();
    $operation = $template->operations()->firstOrFail();

    expect($checker->calls)->toHaveCount(1)
        ->and($checker->calls[0]['template'])->toBe($template->id)
        ->and($checker->calls[0]['checksum'])->toBe($template->currentRevision->checksum)
        ->and($checker->levels)->toBe([$baseLevel])
        ->and($operation->context['report'])->toBe(['changed' => true, 'identical' => false])
        ->and(importIssues($operation, 'central_warning'))->toBe([]);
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
