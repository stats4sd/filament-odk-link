<?php

/*
 * C5 design, section 4.1 (L89, P24, U27): the shipped checker asks ODK Central to convert a workbook on the
 * template's check form, a draft-only form in the platform's project. ODK Central's answer is the verdict;
 * the fake does not convert, so a conversion answer is injected in the recorded shape (`problem-400.15`,
 * `problem-400.16`). Every other answer, and no answer, is "did not check", which fails the import.
 */

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Stats4sd\OdkLink\Core\Central\CentralWorkbookChecker;
use Stats4sd\OdkLink\Core\Central\WorkbookCheckResult;
use Stats4sd\OdkLink\Core\Central\WorkbookCheckStatus;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueSeverity;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookIssue;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

function checkWorkbook(Template $template, string $workbook = 'template-v1.xlsx'): WorkbookCheckResult
{
    return app(CentralWorkbookChecker::class)->check($template, workbookPath($workbook));
}

/** @return array{message: string, code: float, details: array<string, mixed>} the recorded body of a problem */
function recordedProblem(string $fixture): array
{
    return json_decode((string) file_get_contents(workbookPath("fixtures:central/{$fixture}.json")), true)['body'];
}

/** @return list<array{string, string, array<string, mixed>}> code, severity and params of each issue */
function checkIssues(WorkbookCheckResult $result): array
{
    return array_map(fn (WorkbookIssue $issue) => [$issue->code, $issue->severity->value, $issue->params], $result->issues);
}

beforeEach(function () {
    // The platform project the test configuration names.
    $this->central = (new FakeOdkCentral)->hasProject(1, 'Synthetic Platform Project')->fake();
    $this->template = Template::factory()->create();
    $this->form = "/projects/1/forms/{$this->template->central_form_id}";
});

it('does not check, and sends nothing, when ODK Central is not configured', function (string $key) {
    config()->set("odk-link.odk.{$key}", null);

    $result = checkWorkbook($this->template);

    expect($result->status)->toBe(WorkbookCheckStatus::NotConfigured)
        ->and($result->issues)->toBe([])
        ->and($this->central->requests())->toBe([])
        ->and(Project::query()->count())->toBe(0);
})->with(['url', 'username', 'password']);

it('passes a workbook ODK Central converts, on a check form that is never published', function () {
    $result = checkWorkbook($this->template);

    $draft = centralApi()->get("{$this->form}/draft")->json();
    $form = centralApi()->get($this->form)->json();

    expect($result->status)->toBe(WorkbookCheckStatus::Passed)
        ->and($result->issues)->toBe([])
        ->and($draft['version'])->toBe('check')
        ->and($form['publishedAt'])->toBeNull()
        ->and($this->central->requests('POST', '/projects/1/forms'))->toHaveCount(1)
        ->and($this->central->requests('POST', '*/draft/publish'))->toBe([])
        ->and(Project::query()->where('owner_key', 0)->sole()->central_project_id)->toBe(1);
});

it('sends a copy that names the check form, does not waive warnings, and keeps no copy afterwards', function () {
    $copiesBefore = glob(sys_get_temp_dir() . '/odk-link-check-*');
    $stored = hash_file('sha256', workbookPath('template-v1.xlsx'));

    checkWorkbook($this->template);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'https://odk.test/v1/projects/1/forms?publish=false&ignoreWarnings=false'
        && $request->body() !== file_get_contents(workbookPath('template-v1.xlsx')));

    expect(glob(sys_get_temp_dir() . '/odk-link-check-*'))->toBe($copiesBefore)
        ->and(hash_file('sha256', workbookPath('template-v1.xlsx')))->toBe($stored)
        ->and(centralApi()->get('/projects/1/forms')->json())->toHaveCount(1)
        ->and(centralApi()->get('/projects/1/forms')->json('0.xmlFormId'))->toBe($this->template->central_form_id);
});

it('replaces the draft of the check form on a second check, and makes no second form', function () {
    checkWorkbook($this->template);

    $result = checkWorkbook($this->template, 'template-v2.xlsx');

    expect($result->status)->toBe(WorkbookCheckStatus::Passed)
        ->and($this->central->requests('POST', '/projects/1/forms'))->toHaveCount(1)
        ->and($this->central->requests('POST', "{$this->form}/draft"))->toHaveCount(1)
        ->and(centralApi()->get('/projects/1/forms')->json())->toHaveCount(1)
        ->and(centralApi()->get($this->form)->json('publishedAt'))->toBeNull();

    Http::assertSent(fn (Request $request) => $request->url() === "https://odk.test/v1{$this->form}/draft?ignoreWarnings=false");
});

it('replaces the draft when the form appears between the read and the create', function () {
    $recorded = recordedProblem('problem-409.3');
    $this->central->duringNext('POST', '/projects/1/forms', fn () => centralApi()
        ->withBody(file_get_contents(WorkbookEditor::open(workbookPath('template-v1.xlsx'))->set('settings', 'form_id', 2, $this->template->central_form_id)->save()), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->post('/projects/1/forms?publish=false'));

    $result = checkWorkbook($this->template);

    expect($result->status)->toBe(WorkbookCheckStatus::Passed)
        ->and($recorded['code'])->toBe(409.3)
        ->and($this->central->requests('POST', "{$this->form}/draft"))->toHaveCount(1)
        ->and(centralApi()->get("{$this->form}/draft")->json('version'))->toBe('check');
});

it('rejects a workbook ODK Central cannot convert, with ODK Central\'s own error', function () {
    $recorded = recordedProblem('problem-400.15');
    $this->central->failNext('POST', '/projects/1/forms', 400, 400.15, $recorded['message'], details: $recorded['details']);

    $result = checkWorkbook($this->template);

    expect($result->status)->toBe(WorkbookCheckStatus::Rejected)
        ->and(checkIssues($result))->toBe([
            ['central_error', IssueSeverity::Error->value, ['message' => 'The survey element named \'consent\' has no label or hint.', 'code' => '400.15']],
        ])
        ->and($result->central)->toBe(['status' => 400, 'code' => '400.15', 'message' => 'The survey element named \'consent\' has no label or hint.']);
});

it('uses ODK Central\'s message when a rejection carries no error text', function () {
    $this->central->failNext('POST', '/projects/1/forms', 400, 400.15, 'The given XLSForm file was not valid.');

    expect(checkIssues(checkWorkbook($this->template))[0][2]['message'])->toBe('The given XLSForm file was not valid.');
});

it('passes a workbook ODK Central converts with warnings, one issue per warning', function () {
    $recorded = recordedProblem('problem-400.16');
    $this->central->failNext('POST', '/projects/1/forms', 400, 400.16, $recorded['message'], details: $recorded['details']);

    $result = checkWorkbook($this->template);

    expect($result->status)->toBe(WorkbookCheckStatus::Passed)
        ->and(checkIssues($result))->toBe([
            ['central_warning', IssueSeverity::Warning->value, ['message' => 'The following language declarations do not contain valid machine-readable codes: French - Senegal (fr-SN). Learn more: http://xlsform.org#multiple-language-support', 'code' => '400.16']],
        ])
        // The warnings were not waived: nothing was stored, and nothing needs to be.
        ->and(centralApi()->get('/projects/1/forms')->json())->toBe([]);
});

it('reads warnings in the shapes ODK Central has used', function (array $details, array $messages) {
    $this->central->failNext('POST', '/projects/1/forms', 400, 400.16, 'The Form is valid, but with warnings.', details: $details);

    expect(array_column(array_column(checkIssues(checkWorkbook($this->template)), 2), 'message'))->toBe($messages);
})->with([
    'a plain list' => [['warnings' => ['First warning.', 'Second warning.']], ['First warning.', 'Second warning.']],
    'only conversion warnings' => [['warnings' => ['xlsFormWarnings' => ['A conversion warning.']]], ['A conversion warning.']],
    'conversion and workflow warnings together' => [['warnings' => ['xlsFormWarnings' => ['A conversion warning.'], 'workflowWarnings' => [['type' => 'structureChanged', 'details' => ['synthetic_removed_question'], 'reason' => 'Fields have been removed from the form.']]]], ['A conversion warning.', 'Fields have been removed from the form.']],
    'only workflow warnings' => [['warnings' => ['workflowWarnings' => [['type' => 'deletedFormExists', 'reason' => 'A deleted form has this id.']]]], ['A deleted form has this id.']],
    'a workflow warning without a reason' => [['warnings' => ['workflowWarnings' => [['type' => 'structureChanged']]]], ['{"type":"structureChanged"}']],
    'no warning text at all' => [['warnings' => []], ['The Form is valid, but with warnings.']],
]);

it('did not check when ODK Central does not answer or refuses, and never sends the upload twice', function (Closure $arrange, ?array $central) {
    $arrange($this->central);

    $result = checkWorkbook($this->template);

    expect($result->status)->toBe(WorkbookCheckStatus::Unavailable)
        ->and($result->issues)->toBe([])
        ->and($result->central)->toBe($central)
        ->and(count($this->central->requests('POST', '/projects/1/forms')))->toBeLessThanOrEqual(1);
})->with([
    'the upload times out' => [fn (FakeOdkCentral $central) => $central->timeOutNext('POST', '/projects/1/forms', 3), []],
    'the upload is answered 503' => [fn (FakeOdkCentral $central) => $central->failNext('POST', '/projects/1/forms', 503, times: 3), ['status' => 503]],
    'the answer to the upload is lost' => [fn (FakeOdkCentral $central) => $central->loseAnswerOf('POST', '/projects/1/forms'), []],
    'the account may not create forms' => [fn (FakeOdkCentral $central) => $central->failNext('POST', '/projects/1/forms', 403, 403.1, 'The authentication you provided does not have rights to perform that action.'), ['status' => 403, 'code' => '403.1', 'message' => 'The authentication you provided does not have rights to perform that action.']],
    'ODK Central refuses the account' => [fn (FakeOdkCentral $central) => $central->acceptOnly('platform@odk.test', 'another password'), ['status' => 401, 'code' => '401.2', 'message' => 'Could not authenticate with the provided credentials.']],
    'another conversion problem' => [fn (FakeOdkCentral $central) => $central->failNext('POST', '/projects/1/forms', 400, 400.8, 'Unexpected form value.'), ['status' => 400, 'code' => '400.8', 'message' => 'Unexpected form value.']],
]);

it('did not check when the platform project cannot be used, and says why', function (Closure $arrange, string $message) {
    $arrange($this->central);

    $result = checkWorkbook($this->template);

    expect($result->status)->toBe(WorkbookCheckStatus::Unavailable)
        ->and($result->central)->toBe(['message' => $message])
        ->and($this->central->requests('POST', '*/forms*'))->toBe([]);
})->with([
    'the configured project is not on ODK Central' => [
        fn () => config()->set('odk-link.odk.platform_project_id', 44),
        'ODK_PLATFORM_PROJECT_ID is 44, and the platform\'s account finds no such project on ODK Central. Set it to a project that exists, or remove it to have one created.',
    ],
    'the platform project was archived' => [
        fn () => Project::factory()->platform()->create(['central_project_id' => 1, 'archived_at' => now()]),
        'The project for this owner is archived on ODK Central.',
    ],
]);

it('ensures the platform project once, and only confirms it for every later check', function () {
    config()->set('odk-link.odk.platform_project_id', null);

    checkWorkbook($this->template);
    checkWorkbook(Template::factory()->create());

    $project = Project::query()->sole();

    expect($project->owner_key)->toBe(0)
        ->and($this->central->requests('POST', '/projects'))->toHaveCount(1)
        ->and($this->central->requests('GET', "/projects/{$project->central_project_id}"))->toHaveCount(1)
        ->and(centralApi()->get("/projects/{$project->central_project_id}/forms")->json())->toHaveCount(2);
});

it('keeps the platform\'s secrets out of what ODK Central said about the workbook', function () {
    $this->central->failNext('POST', '/projects/1/forms', 400, 400.15, 'Not valid.', details: [
        'error' => 'Conversion failed for platform@odk.test with Bearer synthetic-session-1 and password secret.',
    ]);

    $result = checkWorkbook($this->template);

    expect(json_encode([checkIssues($result), $result->central]))->not->toContain('platform@odk.test', 'synthetic-session-1', 'secret');
});

it('opens no transaction of its own around a request', function () {
    $suiteLevel = DB::transactionLevel();
    $levels = [];
    $watch = function () use (&$levels) {
        $levels[] = DB::transactionLevel();
    };
    $this->central
        ->duringNext('GET', '/projects/1', $watch)
        ->duringNext('GET', $this->form, $watch)
        ->duringNext('POST', '/projects/1/forms', $watch);

    checkWorkbook($this->template);

    expect($levels)->toBe([$suiteLevel, $suiteLevel, $suiteLevel])
        ->and(DB::transactionLevel())->toBe($suiteLevel);
});

it('checks again after a lost answer by replacing the draft the first upload made', function () {
    $this->central->loseAnswerOf('POST', '/projects/1/forms');
    checkWorkbook($this->template);

    $result = checkWorkbook($this->template);

    expect($result->status)->toBe(WorkbookCheckStatus::Passed)
        ->and($this->central->requests('POST', '/projects/1/forms'))->toHaveCount(1)
        ->and($this->central->requests('POST', "{$this->form}/draft"))->toHaveCount(1);
});
