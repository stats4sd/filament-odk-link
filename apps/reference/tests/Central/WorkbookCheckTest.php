<?php

use Stats4sd\OdkLink\Core\Central\FormsEndpoint;
use Stats4sd\OdkLink\Core\Central\WorkbookChecker;
use Stats4sd\OdkLink\Core\Central\WorkbookCheckStatus;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueCode;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookIssue;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Models\Template;
use Tests\Central\Support\XlsForm;

/*
 * The check of a template's workbook by ODK Central (C5 design, section 4): the workbook is uploaded as the
 * draft of the template's check form in the platform's own project, and ODK Central's answer is the verdict.
 */

function coreTemplateWorkbook(): string
{
    return base_path('vendor/stats4sd/odk-link-core/tests/fixtures/workbooks/template-v1.xlsx');
}

/** @return list<string> */
function issueCodes(array $issues): array
{
    return array_map(fn (WorkbookIssue $issue): string => $issue->code, $issues);
}

it('passes a workbook ODK Central converts, on a check form that is never published', function () {
    $template = Template::factory()->create();

    $result = app(WorkbookChecker::class)->check($template, XlsForm::small('synthetic_form'));

    $projectId = (int) Project::query()->whereNull('owner_id')->sole()->central_project_id;
    $form = app(FormsEndpoint::class)->find($projectId, $template->central_form_id);
    $draft = app(FormsEndpoint::class)->draft($projectId, $template->central_form_id);

    expect($result->status)->toBe(WorkbookCheckStatus::Passed, json_encode($result->central))
        ->and($result->issues)->toBe([])
        ->and($form)->not->toBeNull()
        ->and($form?->publishedAt)->toBeNull()
        ->and($draft?->version)->toBe('check')
        // The form is the template's check form, whatever id the workbook names.
        ->and(app(FormsEndpoint::class)->find($projectId, 'synthetic_form'))->toBeNull()
        ->and($this->exchanges->matching('POST /projects/*/forms/*/draft/publish'))->toBe([]);
});

it('replaces the draft of the check form when the template is checked again', function () {
    $template = Template::factory()->create();
    app(WorkbookChecker::class)->check($template, XlsForm::small('synthetic_form'));
    $projectId = (int) Project::query()->whereNull('owner_id')->sole()->central_project_id;

    $result = null;
    $sent = $this->exchanges->during(function () use (&$result, $template): void {
        $result = app(WorkbookChecker::class)->check($template, XlsForm::small('synthetic_form', title: 'Synthetic form, second revision'));
    });

    $forms = "/projects/{$projectId}/forms";

    expect($result->status)->toBe(WorkbookCheckStatus::Passed, json_encode($result->central))
        ->and($sent)->toBe(["GET /projects/{$projectId}", "GET {$forms}/{$template->central_form_id}", "POST {$forms}/{$template->central_form_id}/draft"])
        ->and(app(FormsEndpoint::class)->find($projectId, $template->central_form_id)?->publishedAt)->toBeNull();
});

it('passes the core\'s template workbook, with ODK Central\'s warning about its regional language', function () {
    $template = Template::factory()->create();

    $result = app(WorkbookChecker::class)->check($template, coreTemplateWorkbook());

    $projectId = (int) Project::query()->whereNull('owner_id')->sole()->central_project_id;

    expect($result->status)->toBe(WorkbookCheckStatus::Passed, json_encode($result->central))
        ->and(issueCodes($result->issues))->toBe([IssueCode::CentralWarning->value])
        ->and($result->issues[0]->params['message'])->toContain('French - Senegal (fr-SN)')
        // The warnings were not waived, so ODK Central kept nothing: the answer is the verdict.
        ->and(app(FormsEndpoint::class)->find($projectId, $template->central_form_id))->toBeNull();
});

it('rejects a workbook ODK Central cannot convert, with ODK Central\'s own words', function () {
    $template = Template::factory()->create();

    $result = app(WorkbookChecker::class)->check($template, XlsForm::withUnlabelledQuestion());

    $projectId = (int) Project::query()->whereNull('owner_id')->sole()->central_project_id;

    expect($result->status)->toBe(WorkbookCheckStatus::Rejected, json_encode($result->central))
        ->and(issueCodes($result->issues))->toBe([IssueCode::CentralError->value])
        ->and($result->issues[0]->params['message'])->toContain('consent')
        ->and($result->central['code'] ?? null)->toBe('400.15')
        // A workbook that does not convert leaves no form behind.
        ->and(app(FormsEndpoint::class)->find($projectId, $template->central_form_id))->toBeNull();
});

it('passes a workbook ODK Central converts with a warning, and keeps the warning', function () {
    $template = Template::factory()->create();

    $result = app(WorkbookChecker::class)->check($template, XlsForm::withWarning());

    expect($result->status)->toBe(WorkbookCheckStatus::Passed, json_encode($result->central))
        ->and(issueCodes($result->issues))->toContain(IssueCode::CentralWarning->value)
        ->and(array_unique(issueCodes($result->issues)))->toBe([IssueCode::CentralWarning->value])
        ->and($result->issues[0]->params['message'])->not->toBe('');
});

it('is told by ODK Central that a form id is taken, with the code the check relies on', function () {
    $project = $this->central->createDisposableProject();
    app(FormsEndpoint::class)->create($project['id'], XlsForm::small('synthetic_taken'));

    $failure = null;

    try {
        app(FormsEndpoint::class)->create($project['id'], XlsForm::small('synthetic_taken'));
    } catch (CentralRequestFailed $failed) {
        $failure = $failed;
    }

    expect($failure?->isAlreadyExists())->toBeTrue()
        ->and($failure?->status)->toBe(409)
        ->and($failure?->centralCode)->toBe('409.3');
});
