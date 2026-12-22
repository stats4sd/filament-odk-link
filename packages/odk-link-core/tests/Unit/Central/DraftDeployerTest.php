<?php

/*
 * C6 design, section 6.2: `Central\DraftDeployer` makes ODK Central's draft of a form be one build. Every
 * case asserts what the fake holds afterwards and which writes reached it, because the point of the class is
 * what it does not send: no second create (L64, F30), no file ODK Central has already, nothing after a lost
 * answer but one read.
 */

use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Stats4sd\OdkLink\Core\Central\CentralFailure;
use Stats4sd\OdkLink\Core\Enums\BuildStep;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\DeploymentFailed;
use Stats4sd\OdkLink\Core\Imports\Template\Canonical;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Tests\Support\Central\WorkerKilled;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

beforeEach(function () {
    prepareImports();
    $this->central = (new FakeOdkCentral)->fake();
    [$this->form, $this->template] = buildableForm();
    $this->formRoute = fn (string $suffix = ''): string => '/projects/' . centralProjectOf($this->form) . "/forms/{$this->form->central_form_id}{$suffix}";
});

/** A second build of the form: one file of the template was replaced. */
function nextBuildWithNewLogo(object $test): mixed
{
    supplyFile($test->template, 'logo.png', 'a newer synthetic logo');

    return buildReadyToSend($test->form);
}

it('creates the form with publish=false on the first deploy and replaces the draft on the next', function () {
    $first = buildReadyToSend($this->form);

    sendDraft($first);
    $afterFirst = draftOnCentral($this->central, $this->form);
    $second = nextBuildWithNewLogo($this);
    sendDraft($second);

    expect($afterFirst['version'])->toBe($first->central_version)
        ->and(draftOnCentral($this->central, $this->form)['version'])->toBe($second->central_version)
        ->and($second->central_version)->not->toBe($first->central_version)
        ->and($this->central->requests('POST', '/projects/*/forms'))->toHaveCount(1)
        ->and($this->central->requests('POST', ($this->formRoute)('/draft')))->toHaveCount(1)
        ->and(versionsOnCentral($this->central, $this->form))->toBe([])
        ->and($first->step)->toBe(BuildStep::SchemaRead)
        ->and($first->progress['uploaded_at'])->toBeString();

    Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/forms?publish=false&ignoreWarnings=false'));
});

it("sends nothing when Central already has this build's draft", function () {
    $build = buildReadyToSend($this->form);
    sendDraft($build);
    $schema = $build->schema;

    $sent = centralRequestsDuring($this->central, fn () => sendDraft($build));

    expect(centralWrites($sent))->toBe([])
        ->and($sent)->not->toBe([])
        ->and($build->schema)->toBe($schema);
});

it('adopts the form Central already has after a crash and sends no second create', function () {
    $build = buildReadyToSend($this->form);
    $this->central->dieAfter('POST', '/projects/*/forms');

    expect(fn () => sendDraft($build))->toThrow(WorkerKilled::class);

    $sent = centralRequestsDuring($this->central, fn () => sendDraft($build->refresh()));

    expect(array_filter($sent, fn (string $request): bool => ! str_contains($request, '/attachments/')))->not->toContain('POST /projects/' . centralProjectOf($this->form) . '/forms')
        ->and($this->central->requests('POST', '/projects/*/forms'))->toHaveCount(1)
        ->and($this->central->requests('POST', ($this->formRoute)('/draft')))->toBe([])
        ->and(draftOnCentral($this->central, $this->form)['version'])->toBe($build->central_version)
        ->and(array_filter(draftOnCentral($this->central, $this->form)['attachments']))->toHaveCount(3)
        ->and($build->step)->toBe(BuildStep::SchemaRead);
});

it('reads once after a lost answer and sends no second upload', function (Closure $arrange, string $route) {
    $build = $arrange($this);
    $route = str_replace('{form}', ($this->formRoute)(), $route);
    $this->central->loseAnswerOf('POST', $route);

    sendDraft($build);

    expect($this->central->requests('POST', $route))->toHaveCount(1)
        ->and(draftOnCentral($this->central, $this->form)['version'])->toBe($build->central_version)
        ->and($build->step)->toBe(BuildStep::SchemaRead);
})->with([
    'the create' => [fn (object $test) => buildReadyToSend($test->form), '/projects/*/forms'],
    'the replacement of the draft' => [function (object $test) {
        sendDraft(buildReadyToSend($test->form));

        return nextBuildWithNewLogo($test);
    }, '{form}/draft'],
    'one file' => [fn (object $test) => buildReadyToSend($test->form), '{form}/draft/attachments/logo.png'],
]);

it('fails after an unanswered upload that ODK Central did not act on, without sending it again', function () {
    $build = buildReadyToSend($this->form);
    $this->central->timeOutNext('POST', '/projects/*/forms');

    expect(fn () => sendDraft($build))->toThrow(fn (CentralRequestFailed $failed) => expect($failed->outcomeUnknown)->toBeTrue())
        ->and($this->central->requests('POST', '/projects/*/forms'))->toHaveCount(1)
        ->and($build->refresh()->step)->toBe(BuildStep::Built);
});

it('replaces the draft when the create is refused because the form already exists', function () {
    sendDraft(buildReadyToSend($this->form));
    $second = nextBuildWithNewLogo($this);
    // The read before the create misses the form, as when it appears between the two.
    $this->central->failNext('GET', ($this->formRoute)(), 404, 404.1, 'Could not find the resource you were looking for.');

    sendDraft($second);

    expect($this->central->requests('POST', '/projects/*/forms'))->toHaveCount(2)
        ->and($this->central->requests('POST', ($this->formRoute)('/draft')))->toHaveCount(1)
        ->and(draftOnCentral($this->central, $this->form)['version'])->toBe($second->central_version);
});

it('makes the draft from the published version when what is live is this build', function () {
    $build = buildReadyToSend($this->form);
    sendDraft($build);
    centralApi()->post(($this->formRoute)('/draft/publish') . "?version={$build->central_version}");
    $workbooksBefore = count($this->central->requests('POST', '/projects/*/forms'));

    $sent = centralRequestsDuring($this->central, fn () => sendDraft($build));

    expect(centralWrites($sent))->toBe(['POST ' . ($this->formRoute)('/draft')])
        ->and(draftOnCentral($this->central, $this->form)['version'])->toBe($build->central_version)
        ->and(versionsOnCentral($this->central, $this->form))->toBe([$build->central_version])
        ->and($this->central->requests('POST', '/projects/*/forms'))->toHaveCount($workbooksBefore);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/draft') && in_array($request->body(), ['', '[]', '{}'], true));
});

it("shows Central's warnings and sends the workbook once more", function () {
    $build = buildReadyToSend($this->form);
    $this->central->warnOnUpload($this->form->central_form_id, [
        'xlsFormWarnings' => ['[row : 4] Question has no label. https://odk.test/v1/key/synthetic-token-value/projects/1'],
        'workflowWarnings' => [['type' => 'structureChanged', 'details' => ['synthetic_removed_question'], 'reason' => 'Fields have been removed from the form.']],
    ]);

    $handle = sendDraft($build);

    $warnings = Operation::query()->findOrFail($handle->operationId)->context['central_warnings'];

    expect($warnings)->toHaveCount(2)
        ->and($warnings[0])->toContain('Question has no label')->not->toContain('synthetic-token-value')
        ->and($warnings[1])->toBe('Fields have been removed from the form.')
        ->and($this->central->requests('POST', '/projects/*/forms'))->toHaveCount(2)
        ->and(draftOnCentral($this->central, $this->form)['version'])->toBe($build->central_version);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/forms?publish=false&ignoreWarnings=false'));
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/forms?publish=false&ignoreWarnings=true'));
});

it('fails with form_rejected_by_central when ODK Central cannot convert the workbook, and keeps what it said', function () {
    $build = buildReadyToSend($this->form);
    $this->central->rejectUpload($this->form->central_form_id, 'The survey sheet is either empty or missing important column headers.');

    expect(fn () => sendDraft($build))->toThrow(function (DeploymentFailed $failed) {
        expect($failed->failureCode())->toBe(DeploymentFailed::FormRejectedByCentral)
            ->and($failed->central['code'])->toBe('400.15')
            ->and($failed->getMessage())->toBe(__('odk-link::operations.failures.form_rejected_by_central'));
    });

    expect($this->central->requests('POST', '/projects/*/forms'))->toHaveCount(1)
        ->and(draftOnCentral($this->central, $this->form))->toBeNull()
        ->and($build->refresh()->step)->toBe(BuildStep::Built);
});

it('uploads only the attachments whose bytes differ', function () {
    sendDraft(buildReadyToSend($this->form));
    $second = nextBuildWithNewLogo($this);

    $handle = sendDraft($second);

    expect($this->central->requests('POST', ($this->formRoute)('/draft/attachments/*')))->toBe([
        'POST ' . ($this->formRoute)('/draft/attachments/farms.csv'),
        'POST ' . ($this->formRoute)('/draft/attachments/logo.png'),
        'POST ' . ($this->formRoute)('/draft/attachments/villages.csv'),
        'POST ' . ($this->formRoute)('/draft/attachments/logo.png'),
    ])
        ->and(draftOnCentral($this->central, $this->form)['attachments']['logo.png'])->toBe(md5('a newer synthetic logo'))
        ->and(array_keys($second->progress['attachments']))->toBe(['logo.png'])
        ->and($second->progress['attachments']['logo.png']['md5'])->toBe(md5('a newer synthetic logo'))
        ->and(Operation::query()->findOrFail($handle->operationId)->counts)->toMatchArray(['attachments_total' => 3, 'attachments_sent' => 1, 'attachments_skipped' => 0]);
});

/**
 * Answers the next read of the draft's attachments with these names, none uploaded, and the read after the
 * last upload with the same names, each uploaded unless named in `$never`.
 *
 * @param  list<string>  $names
 * @param  list<string>  $never
 */
function centralExpects(object $test, array $names, string $lastUpload, array $never = []): void
{
    $route = '/projects/*/forms/*/draft/attachments';
    $listing = fn (bool $uploaded): string => (string) json_encode(array_map(fn (string $name): array => [
        'name' => $name,
        'type' => 'file',
        'exists' => $uploaded && ! in_array($name, $never, true),
        'blobExists' => $uploaded && ! in_array($name, $never, true),
        'datasetExists' => false,
        'hash' => null,
    ], $names));

    $test->central->answerNext('GET', $route, 200, $listing(false), ['Content-Type' => 'application/json']);
    $test->central->duringNext(
        'POST',
        ($test->formRoute)("/draft/attachments/{$lastUpload}"),
        fn () => $test->central->answerNext('GET', $route, 200, $listing(true), ['Content-Type' => 'application/json']),
    );
}

it('uploads nothing Central does not expect', function () {
    $build = buildReadyToSend($this->form);
    centralExpects($this, ['logo.png', 'villages.csv'], lastUpload: 'villages.csv');
    Log::spy();

    $handle = sendDraft($build);

    expect($this->central->requests('POST', ($this->formRoute)('/draft/attachments/farms.csv')))->toBe([])
        ->and($this->central->requests('POST', ($this->formRoute)('/draft/attachments/*')))->toHaveCount(2)
        ->and($build->progress['skipped_attachments'])->toBe(['farms.csv'])
        ->and(Operation::query()->findOrFail($handle->operationId)->counts)->toMatchArray(['attachments_total' => 2, 'attachments_sent' => 2, 'attachments_skipped' => 1]);

    Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context) => ($context['names'] ?? null) === ['farms.csv']);
});

it('fails with attachment_not_supplied when the draft expects a file the build does not carry', function () {
    $build = buildReadyToSend($this->form);
    centralExpects($this, ['farms.csv', 'logo.png', 'villages.csv', 'households.csv'], lastUpload: 'villages.csv', never: ['households.csv']);

    expect(fn () => sendDraft($build))->toThrow(function (DeploymentFailed $failed) {
        expect($failed->failureCode())->toBe(DeploymentFailed::AttachmentNotSupplied)
            ->and($failed->params)->toBe(['count' => 1, 'names' => 'households.csv'])
            ->and($failed->getMessage())->toContain('households.csv');
    });

    expect($build->refresh()->step)->toBe(BuildStep::AttachmentsDone)
        ->and($build->schema)->toBeNull()
        ->and($build->progress)->not->toHaveKey('draft_token');
});

it('writes the schema once and keeps the draft token encrypted', function () {
    $build = buildReadyToSend($this->form);

    sendDraft($build);

    $draft = draftOnCentral($this->central, $this->form);
    $fields = centralApi()->get(($this->formRoute)('/draft/fields'))->json();

    expect($fields)->not->toBeEmpty()
        ->and(Canonical::same($build->schema, $fields))->toBeTrue()
        ->and($build->progress['draft_token'])->not->toBe($draft['draftToken'])
        ->and(Crypt::decryptString($build->progress['draft_token']))->toBe($draft['draftToken'])
        ->and(json_encode($build->toArray()))->not->toContain($draft['draftToken']);

    $stored = $build->progress['draft_token'];
    sendDraft($build);

    expect(Canonical::same($build->refresh()->schema, $fields))->toBeTrue()
        ->and($build->progress['draft_token'])->toBe($stored);
});

it('holds no transaction open during any request', function () {
    $build = buildReadyToSend($this->form);
    $outside = DB::transactionLevel();
    $levels = [];
    Event::listen(RequestSending::class, function () use (&$levels) {
        $levels[] = DB::transactionLevel();
    });

    sendDraft($build);

    expect($levels)->not->toBeEmpty()
        ->and(array_unique($levels))->toBe([$outside]);
});

it('fails as any request does when ODK Central is down, and goes on from what is there the next time', function () {
    $build = buildReadyToSend($this->form);
    $this->central->failNext('POST', ($this->formRoute)('/draft/attachments/logo.png'), 503);

    expect(fn () => sendDraft($build))->toThrow(fn (CentralRequestFailed $failed) => expect($failed->failure)->toBe(CentralFailure::Unavailable));

    $sent = centralRequestsDuring($this->central, fn () => sendDraft($build->refresh()));

    expect(centralWrites($sent))->toBe([
        'POST ' . ($this->formRoute)('/draft/attachments/logo.png'),
        'POST ' . ($this->formRoute)('/draft/attachments/villages.csv'),
    ])->and($build->step)->toBe(BuildStep::SchemaRead);
});
