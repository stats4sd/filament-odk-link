<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use Stats4sd\OdkLink\Core\Contracts\SubmissionProcessor;
use Stats4sd\OdkLink\Core\Jobs\OdkSubmissions\ProcessOdkSubmission;
use Stats4sd\OdkLink\Core\Models\OdkLink\Submission;
use Stats4sd\OdkLink\Core\Models\OdkLink\XlsformVersion;
use Stats4sd\OdkLink\Core\Services\OdkLinkService;

class SubmissionProcessingRecorder
{
    public array $calls = [];
}

/** Implements SubmissionProcessor again at C9: the contract now takes a SubmissionChange. */
class InjectedSubmissionProcessor
{
    public function __construct(private SubmissionProcessingRecorder $recorder) {}

    public function process(Submission $submission): void
    {
        $this->recorder->calls[] = [$submission->id, $submission->content];
    }
}

function arrangeProcessOdkSubmission(object $test): void
{
    $test->service = Mockery::mock(OdkLinkService::class);
    app()->instance(OdkLinkService::class, $test->service);
    $test->submission = new Submission;
    $test->submission->id = 7;
    $test->entry = ['__id' => 'uuid-abc'];
    $test->version = new XlsformVersion;
}

it('ingests successfully with the default null processor', function () {
    arrangeProcessOdkSubmission($this);
    $this->service->shouldReceive('processSubmission')->once()->with($this->submission, $this->entry, $this->version);
    (new ProcessOdkSubmission($this->submission, $this->entry, $this->version))->handle();
})->skip(restoreIn('C9', 'L96', 'ProcessOdkSubmission was removed; re-point at the C9 host callback'));

it('resolves an injected processor after ingestion and passes the processed submission', function () {
    arrangeProcessOdkSubmission($this);
    $recorder = new SubmissionProcessingRecorder;
    app()->instance(SubmissionProcessingRecorder::class, $recorder);
    config()->set('odk-link.contracts.submission_processor', InjectedSubmissionProcessor::class);
    $this->service->shouldReceive('processSubmission')->once()->andReturnUsing(function (Submission $submission) {
        $submission->content = ['processed' => true];
    });
    (new ProcessOdkSubmission($this->submission, $this->entry, $this->version))->handle();
    expect($recorder->calls)->toBe([[7, ['processed' => true]]]);
})->skip(restoreIn('C9', 'L96', 'ProcessOdkSubmission was removed; re-point at the C9 host callback'));

it('propagates processor failures after ingestion', function () {
    arrangeProcessOdkSubmission($this);
    $this->service->shouldReceive('processSubmission')->once();
    $processor = Mockery::mock(SubmissionProcessor::class);
    $processor->shouldReceive('process')->once()->with($this->submission)->andThrow(new RuntimeException('Processor failed'));
    app()->instance(SubmissionProcessor::class, $processor);
    expect(fn () => (new ProcessOdkSubmission($this->submission, $this->entry, $this->version))->handle())->toThrow(RuntimeException::class, 'Processor failed');
})->skip(restoreIn('C9', 'L96', 'ProcessOdkSubmission was removed; re-point at the C9 host callback'));

it('does not invoke host post processing if core ingestion fails', function () {
    arrangeProcessOdkSubmission($this);
    $this->service->shouldReceive('processSubmission')->once()->andThrow(new RuntimeException('Ingestion failed'));
    $processor = Mockery::mock(SubmissionProcessor::class);
    $processor->shouldNotReceive('process');
    app()->instance(SubmissionProcessor::class, $processor);
    expect(fn () => (new ProcessOdkSubmission($this->submission, $this->entry, $this->version))->handle())->toThrow(RuntimeException::class, 'Ingestion failed');
})->skip(restoreIn('C9', 'L96', 'ProcessOdkSubmission was removed; re-point at the C9 host callback'));

it('rejects an invalid configured processor before ingesting the submission', function () {
    arrangeProcessOdkSubmission($this);
    $this->service->shouldNotReceive('processSubmission');
    config()->set('odk-link.contracts.submission_processor', stdClass::class);

    expect(fn () => (new ProcessOdkSubmission($this->submission, $this->entry, $this->version))->handle())->toThrow(InvalidArgumentException::class, 'odk-link.contracts.submission_processor');
})->skip(restoreIn('C9', 'L96', 'ProcessOdkSubmission was removed; re-point at the C9 host callback'));

it('rejects populated legacy callbacks before ingesting instead of silently skipping host logic', function (string $legacy, array $value) {
    arrangeProcessOdkSubmission($this);
    $this->service->shouldNotReceive('processSubmission');
    config()->set("odk-link.submission.{$legacy}", $value);
    expect(fn () => (new ProcessOdkSubmission($this->submission, $this->entry, $this->version))->handle())->toThrow(InvalidArgumentException::class, "odk-link.submission.{$legacy}");
})->with([
    ['process_method', ['class' => 'LegacyProcessor', 'method' => 'run']],
    ['process_method', ['class' => 'LegacyProcessor', 'method' => null]],
    ['foreign_key_process_method', ['class' => null, 'method' => 'run']],
])->skip(restoreIn('C9', 'L96', 'ProcessOdkSubmission was removed; re-point at the C9 host callback'));
