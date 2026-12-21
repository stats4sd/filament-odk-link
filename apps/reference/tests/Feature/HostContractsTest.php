<?php

/** The skipped bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use App\Models\Team;
use App\Models\User;
use App\OdkLink\ReferenceAdministrators;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Models\Role;
use Stats4sd\OdkLink\Core\Contracts\AdministratorResolver;
use Stats4sd\OdkLink\Core\Contracts\OperationNotifier;
use Stats4sd\OdkLink\Core\Contracts\SubmissionProcessor;
use Stats4sd\OdkLink\Core\Events\XlsformModuleVersionWasImported;
use Stats4sd\OdkLink\Core\Jobs\FinishXlsformTemplateImport;
use Stats4sd\OdkLink\Core\Jobs\OdkSubmissions\ProcessOdkSubmission;
use Stats4sd\OdkLink\Core\Models\OdkLink\Submission;
use Stats4sd\OdkLink\Core\Models\OdkLink\XlsformModuleVersion;
use Stats4sd\OdkLink\Core\Models\OdkLink\XlsformVersion;
use Stats4sd\OdkLink\Core\Services\OdkLinkService;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;
use Stats4sd\OdkLink\Core\Support\CurrentOwner;
use Stats4sd\OdkLink\Core\Support\OperationNotification;
use Stats4sd\OdkLink\Filament\Support\FilamentOperationNotifier;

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

it('finishes an imported module and routes its notification through the hosts administrator policy', function () {
    $admin = User::factory()->create();
    $admin->assignRole(Role::findOrCreate('Super Admin', 'web'));
    User::factory()->create();
    $notifier = Mockery::mock(OperationNotifier::class);
    $notifier->shouldReceive('send')->once()->withArgs(fn (OperationNotification $notification, Collection $recipients) => $notification->id === 'xlsform_module_version_imported' && ! $notification->database && $notification->broadcast && $recipients->pluck('id')->all() === [$admin->id]);
    app()->instance(OperationNotifier::class, $notifier);
    Event::fake([XlsformModuleVersionWasImported::class]);
    $templateId = DB::table('xlsform_templates')->insertGetId(['title' => 'Imported fixture']);
    $moduleId = DB::table('xlsform_modules')->insertGetId(['xlsform_template_id' => $templateId, 'name' => 'module', 'label' => 'Module']);
    $versionId = DB::table('xlsform_module_versions')->insertGetId(['xlsform_module_id' => $moduleId, 'name' => 'Questions', 'processing' => true]);
    $version = XlsformModuleVersion::findOrFail($versionId);

    (new FinishXlsformTemplateImport($version))->handle();

    expect((bool) $version->fresh()->processing)->toBeFalse();
    Event::assertDispatched(XlsformModuleVersionWasImported::class);
})->skip(restoreIn('C3', 'L62', 'FinishXlsformTemplateImport was removed; import notifications go through the host administrator policy'));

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

it('reads the selected tenant on every current owner resolution', function () {
    $this->actingAs(User::factory()->create());
    $first = Team::factory()->create();
    $second = Team::factory()->create();
    Filament::setCurrentPanel(Filament::getPanel('team'));
    Filament::setTenant($first);
    expect(app(CurrentOwner::class)->current()->is($first))->toBeTrue();
    Filament::setTenant($second);
    expect(app(CurrentOwner::class)->current()->is($second))->toBeTrue();
    Filament::setTenant(null);
    expect(app(CurrentOwner::class)->current())->toBeNull();
})->skip(retireWithApproval('P4', 'CurrentOwner is removed: the core has no ambient tenant; tenancy itself stays covered by TeamPanelTest'));
