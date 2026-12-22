<?php

/** The skipped bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use App\Models\Team;
use App\Models\User;
use App\OdkLink\ReferenceAdministrators;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Stats4sd\OdkLink\Core\Actions\CreateTemplate;
use Stats4sd\OdkLink\Core\Actions\ImportTemplate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Contracts\AdministratorResolver;
use Stats4sd\OdkLink\Core\Contracts\OperationNotifier;
use Stats4sd\OdkLink\Core\Contracts\SubmissionProcessor;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookUpload;
use Stats4sd\OdkLink\Core\Jobs\OdkSubmissions\ProcessOdkSubmission;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\OdkLink\Submission;
use Stats4sd\OdkLink\Core\Models\OdkLink\XlsformVersion;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Services\OdkLinkService;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;
use Stats4sd\OdkLink\Core\Support\OperationNotification;
use Stats4sd\OdkLink\Filament\Support\FilamentOperationNotifier;
use Tests\Support\PassingWorkbookChecker;

class ReferenceSubmissionRecorder
{
    public ?Submission $received = null;
}

/** Implements SubmissionProcessor again at C9: the contract now takes a SubmissionChange. */
class ReferenceTestProcessor
{
    public function __construct(private ReferenceSubmissionRecorder $recorder) {}

    public function process(Submission $submission): void
    {
        $this->recorder->received = $submission;
    }
}

it('resolves host contracts and UI defaults in a worker without visiting a panel', function () {
    expect(app(ConfiguredModels::class)->formOwnerClass())->toBe(Team::class)
        ->and(app(ConfiguredModels::class)->userClass())->toBe(User::class)
        ->and(app(AdministratorResolver::class))->toBeInstanceOf(ReferenceAdministrators::class)
        ->and(app(OperationNotifier::class))->toBeInstanceOf(FilamentOperationNotifier::class);
});

it('selects no recipients before the host administrator role exists', function () {
    User::factory()->create();
    expect(app(AdministratorResolver::class)->administrators())->toBeEmpty();
});

it('imports a workbook and routes its notification through the hosts administrator policy', function () {
    Storage::fake(config('odk-link.storage.disk'));
    PassingWorkbookChecker::install();
    Language::query()->create(['tag' => 'en', 'name' => 'English']);
    Language::query()->create(['tag' => 'fr', 'name' => 'French']);
    $admin = User::factory()->create();
    $admin->assignRole(Role::findOrCreate('Super Admin', 'web'));
    User::factory()->create();
    $notifier = Mockery::mock(OperationNotifier::class);
    $notifier->shouldReceive('send')->once()->withArgs(fn (OperationNotification $notification, Collection $recipients) => $notification->id === 'template_import_completed' && ! $notification->database && $notification->broadcast && $recipients->pluck('id')->all() === [$admin->id]);
    app()->instance(OperationNotifier::class, $notifier);

    $template = app(CreateTemplate::class)->handle(Actor::system('reference test'), 'Imported fixture');
    $operation = app(ImportTemplate::class)->handle(
        Actor::system('reference test'),
        $template,
        new WorkbookUpload(base_path('vendor/stats4sd/odk-link-core/tests/fixtures/multilang-form.xlsx'), 'multilang-form.xlsx'),
    );

    expect($operation->refresh()->status)->toBe(OperationStatus::Succeeded)
        ->and($template->refresh()->current_revision_id)->toBe($operation->context['revision_id'])
        ->and($template->modules()->count())->toBe(1)
        ->and(SurveyRow::query()->count())->toBe(2);
});

it('resolves a container injected processor after the core has processed the submission', function () {
    $recorder = new ReferenceSubmissionRecorder;
    app()->instance(ReferenceSubmissionRecorder::class, $recorder);
    config()->set('odk-link.contracts.submission_processor', ReferenceTestProcessor::class);
    $service = Mockery::mock(OdkLinkService::class);
    $service->shouldReceive('processSubmission')->once()->andReturnUsing(function (Submission $submission) {
        $submission->content = ['ingested' => true];
    });
    app()->instance(OdkLinkService::class, $service);
    $submission = new Submission;

    (new ProcessOdkSubmission($submission, [], new XlsformVersion))->handle();

    expect($recorder->received)->toBe($submission)->and($recorder->received->content)->toBe(['ingested' => true]);
})->skip(restoreIn('C9', 'L96', 'ProcessOdkSubmission was removed; the host processor runs after the core has processed the submission'));
