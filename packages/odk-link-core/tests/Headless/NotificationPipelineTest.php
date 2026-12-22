<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Contracts\AdministratorResolver;
use Stats4sd\OdkLink\Core\Contracts\OperationNotifier;
use Stats4sd\OdkLink\Core\Events\TemplateImportCompleted;
use Stats4sd\OdkLink\Core\Exports\XlsformExport\XlsformWorkbookExport;
use Stats4sd\OdkLink\Core\Listeners\SendTemplateImportCompletedNotification;
use Stats4sd\OdkLink\Core\Models\OdkLink\Xlsform;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\LockKind;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Support\OperationNotification;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\CapturingNotifier;
use Stats4sd\OdkLink\Core\Tests\Support\Central\FakeCentralWorkbookChecker;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

class CapturedOperationNotifications implements OperationNotifier
{
    public array $deliveries = [];

    public function send(OperationNotification $notification, Collection $recipients): void
    {
        $this->deliveries[] = [$notification, $recipients];
    }
}

/** A form that builds, its owner, a user who may deploy and publish it, one administrator and a capturing notifier. */
function arrangeDeployPipeline(object $test): void
{
    prepareImports();
    // The headless host sets neither: a deploy encrypts the draft token and needs ODK Central configured.
    config()->set('app.key', 'base64:' . base64_encode(str_repeat('a', 32)));
    config()->set('odk-link.odk', [...config('odk-link.odk'), 'url' => 'https://odk.test', 'username' => 'platform@odk.test', 'password' => 'secret', 'platform_project_id' => null]);
    $test->central = (new FakeOdkCentral)->fake();
    [$test->form, , $test->owner] = buildableForm();
    $test->owner->forceFill(['name' => 'Alternate host'])->save();
    $test->actor = User::create(['name' => 'Initiator']);
    $test->admin = User::create(['name' => 'Administrator']);
    $test->notifier = CapturingNotifier::install($test->admin);
    GrantTable::install()->grant($test->actor, [Ability::FormsDeploy, Ability::FormsPublish], [Access::View, Access::Change], $test->owner);
}

function arrangeNotificationPipeline(object $test): void
{
    $test->notifier = new CapturedOperationNotifications;
    app()->instance(OperationNotifier::class, $test->notifier);
    $test->actor = User::create(['name' => 'Initiator']);
    $test->owner = Team::createQuietly(['name' => 'Alternate host']);
    $template = makeXlsformTemplate();
    $id = DB::table('xlsforms')->insertGetId([
        'xlsform_template_id' => $template->id,
        'owner_id' => $test->owner->id,
        'title' => 'Field survey',
        'processing' => true,
    ]);
    $test->form = Xlsform::findOrFail($id);
}

// Restored in C6b from "serializes a host actor and delivers the original broadcast-only success payload": the
// job carries ids, and the person who asked is told once, in a notification that is not kept.
it('tells the person who asked that the draft is ready or the form is published, and not the administrators', function (OperationType $type, string $id, string $title, string $body) {
    arrangeDeployPipeline($this);

    $operation = runFormJob(unserialize(serialize(queuedFormRun($this->form, $type, Actor::user($this->actor)))));

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($this->notifier->deliveries)->toHaveCount(1);
    [$notification, $recipients] = $this->notifier->deliveries[0];

    expect($recipients->sole()->is($this->actor))->toBeTrue()
        ->and($notification->id)->toBe($id)
        ->and($notification->title)->toBe($title)
        ->and((string) $notification->body)->toBe(str_replace(['{title}', '{version}', '{id}'], [$this->form->title, (string) publishedBuildOf($this->form)?->central_version, $operation->id], $body))
        ->and($notification->severity)->toBe('success')
        ->and($notification->database)->toBeFalse()
        ->and($notification->persistent)->toBeFalse()
        ->and($notification->broadcast)->toBeTrue()
        ->and($notification->operationId)->toBe($operation->id)
        ->and($notification->subjectLabel)->toBe($this->form->title)
        ->and($notification->ownerName)->toBe('Alternate host');
})->with([
    'a deploy' => [OperationType::Deploy, 'form_draft_deployed', 'Draft ready to test', 'The draft of "{title}" was sent to ODK Central and is ready to test. Operation #{id}.'],
    'a publish' => [OperationType::Publish, 'form_published', 'Form published', '"{title}" is published on ODK Central as version {version}. Operation #{id}.'],
]);

// Restored in C6b from "retains missing-model failure for deleted queued actors without an administrator
// fallback", with L62's rule: the job carries ids, so a requester deleted while it was queued does not stop
// it, and the administrators are told instead. The final proof of L62 is C9's.
it('runs for a requester who was deleted while it was queued, and tells the administrators', function (OperationType $type, string $id) {
    arrangeDeployPipeline($this);
    $operation = queuedFormRun($this->form, $type, Actor::user($this->actor));
    $this->actor->delete();

    $operation = runFormJob($operation);

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($operation->requested_by)->toBeNull()
        ->and($this->notifier->deliveries)->toHaveCount(1)
        ->and($this->notifier->deliveries[0][1]->sole()->is($this->admin))->toBeTrue()
        ->and($this->notifier->deliveries[0][0]->id)->toBe($id);
})->with([
    'a deploy' => [OperationType::Deploy, 'form_draft_deployed'],
    'a publish' => [OperationType::Publish, 'form_published'],
]);

// Restored in C6b from "clears processing and delivers deployment failures to the initiating actor first".
it('releases the lock and tells the person who asked first when a deploy or a publish fails', function (OperationType $type) {
    arrangeDeployPipeline($this);
    app()->instance(AdministratorResolver::class, new class implements AdministratorResolver
    {
        public function administrators(): Collection
        {
            throw new RuntimeException('Administrators must not be resolved for an initiating user');
        }
    });
    $this->central->rejectUpload($this->form->central_form_id, 'Original deployment error from ODK Central');

    $operation = runFormJob(queuedFormRun($this->form, $type, Actor::user($this->actor)));

    expect($operation->status)->toBe(OperationStatus::Failed)
        ->and($operation->failure_code)->toBe('form_rejected_by_central')
        ->and(operations()->active($this->form, LockKind::FormBuild))->toBeNull()
        ->and($this->notifier->deliveries)->toHaveCount(1);
    [$notification, $recipients] = $this->notifier->deliveries[0];

    expect($recipients->sole()->is($this->actor))->toBeTrue()
        ->and((string) $notification->body)->toContain(__('odk-link::operations.failures.form_rejected_by_central'))
        ->and((string) $notification->body)->not->toContain('Original deployment error')
        ->and($notification->operationId)->toBe($operation->id)
        ->and($notification->database)->toBeTrue()
        ->and($notification->broadcast)->toBeTrue()
        ->and($notification->persistent)->toBeTrue();
})->with([OperationType::Deploy, OperationType::Publish]);

// Restored in C6b from "contains secondary recipient or transport failures after processing cleanup".
it('contains a recipient or transport failure after the run is closed', function (OperationType $type, string $failure, bool $fails) {
    arrangeDeployPipeline($this);
    Log::spy();

    if ($failure === 'recipients') {
        app()->instance(AdministratorResolver::class, new class implements AdministratorResolver
        {
            public function administrators(): Collection
            {
                throw new RuntimeException('Recipient service down');
            }
        });
    } else {
        app()->instance(OperationNotifier::class, new class implements OperationNotifier
        {
            public function send(OperationNotification $notification, Collection $recipients): void
            {
                throw new RuntimeException('Transport down');
            }
        });
    }

    if ($fails) {
        $this->central->rejectUpload($this->form->central_form_id, 'Synthetic conversion error');
    }

    // Nobody asked when the recipients are what fails: the administrators are looked for.
    $operation = runFormJob(queuedFormRun($this->form, $type, $failure === 'recipients' ? null : Actor::user($this->actor)));

    expect($operation->status)->toBe($fails ? OperationStatus::Failed : OperationStatus::Succeeded, (string) json_encode($operation->errors))
        ->and(operations()->active($this->form, LockKind::FormBuild))->toBeNull()
        ->and($this->form->refresh()->draft_build_id === null)->toBe($fails);

    Log::shouldHaveReceived('error')->with(
        $fails ? 'Failed to deliver an ODK Link operation failure notification.' : 'Failed to deliver an ODK Link form deployment notification.',
        Mockery::on(fn (array $context) => $context['exception_class'] === RuntimeException::class),
    )->once();
})->with([OperationType::Deploy, OperationType::Publish])->with(['recipients', 'transport'])->with(['a failed run' => true, 'a finished run' => false]);

it('finishes imports and emits domain events with no administrators', function () {
    prepareImports();
    $notifier = CapturingNotifier::install();
    Event::fake([TemplateImportCompleted::class]);
    $template = Template::factory()->create();

    $operation = importWorkbook($template, workbookPath('template-v1.xlsx'));

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($template->refresh()->current_revision_id)->not->toBeNull();
    Event::assertDispatchedTimes(TemplateImportCompleted::class, 1);

    // The listener itself, with the event the job raised: nobody requested the import and there is no administrator.
    app(SendTemplateImportCompletedNotification::class)->handle(new TemplateImportCompleted($template->id, $template->current_revision_id, 1, $operation->id, null, null, true, false, 4));

    expect($notifier->deliveries)->toBeEmpty();
});

it('delivers import completion through host recipients with duplicates removed', function () {
    prepareImports();
    $admin = User::create(['name' => 'Administrator']);
    $notifier = CapturingNotifier::install($admin, clone $admin);

    $operation = importWorkbook(Template::factory()->create(['title' => 'Household survey']), workbookPath('template-v1.xlsx'));

    expect($notifier->deliveries)->toHaveCount(1);
    [$notification, $recipients] = $notifier->deliveries[0];

    expect($recipients)->toHaveCount(1)
        ->and($recipients->sole()->is($admin))->toBeTrue()
        ->and($notification->id)->toBe('template_import_completed')
        ->and($notification->database)->toBeFalse()
        ->and($notification->persistent)->toBeFalse()
        ->and($notification->broadcast)->toBeTrue()
        ->and($notification->operationId)->toBe($operation->id)
        ->and($notification->subjectLabel)->toBe('Household survey')
        ->and($notification->severity)->toBe('warning')
        ->and((string) $notification->body)->toBe("Revision 1 of \"Household survey\" was imported. It has 3 warning(s) to review. Operation #{$operation->id}.");
});

it('sends the completion to the person who uploaded, and not to the administrators', function () {
    prepareImports();
    $admin = User::create(['name' => 'Administrator']);
    $importer = User::create(['name' => 'Importer']);
    $notifier = CapturingNotifier::install($admin);
    GrantTable::install()->grant($importer, Ability::TemplatesManage, Access::Change);

    importWorkbook(Template::factory()->create(), WorkbookBuilder::small()->path(), $importer);

    expect($notifier->deliveries)->toHaveCount(1)
        ->and($notifier->deliveries[0][1]->sole()->is($importer))->toBeTrue();
});

it('says so when an identical upload changed nothing, and when ODK Central checked the workbook', function () {
    prepareImports();
    $notifier = CapturingNotifier::install(User::create(['name' => 'Administrator']));
    FakeCentralWorkbookChecker::install();
    $template = Template::factory()->create(['title' => 'Small']);

    importWorkbook($template, WorkbookBuilder::small()->path());
    $path = WorkbookBuilder::small()->path();
    importWorkbook($template, $path);
    $identical = importWorkbook($template, $path);

    expect((string) $notifier->deliveries[0][0]->body)->toBe('Revision 1 of "Small" was imported. Operation #' . ($identical->id - 2) . '.')
        ->and($notifier->deliveries[0][0]->severity)->toBe('success')
        ->and((string) $notifier->deliveries[2][0]->body)->toBe("Revision 3 of \"Small\" was stored. Its content is what the template already had, so nothing changed. Operation #{$identical->id}.");
});

it('sends one failure notification and no completion when an import fails', function () {
    prepareImports();
    $notifier = CapturingNotifier::install(User::create(['name' => 'Administrator']));

    $operation = importWorkbook(Template::factory()->create(), workbookPath('malformed/duplicate-choices.xlsx'));

    expect($operation->status)->toBe(OperationStatus::Failed)
        ->and($notifier->deliveries)->toHaveCount(1)
        ->and($notifier->deliveries[0][0]->id)->not->toBe('template_import_completed')
        ->and((string) $notifier->deliveries[0][0]->body)->toContain('The workbook has 1 problem(s) and was not imported.');
});

// "rejects invalid authenticated actors before marking forms as processing" moved in C6b to
// Unit/Actions/DeployDraftTest and Unit/Actions/PublishFormTest: "refuses a user that is not the configured
// platform user before any run exists".

it('preserves export failure truncation and actor delivery after cleanup', function () {
    arrangeNotificationPipeline($this);
    $message = str_repeat('X', 250);
    (new XlsformWorkbookExport($this->form, $this->actor))->failed(new RuntimeException($message));
    [$notification, $recipients] = $this->notifier->deliveries[0];
    expect($notification->body)->toBe(Str::limit($message, 200))
        ->and($notification->title)->toBe('Form file generation failed: Field survey')
        ->and($notification->database)->toBeTrue()
        ->and($recipients->sole()->is($this->actor))->toBeTrue()
        ->and($this->form->fresh()->processing)->toBe(0);
})->skip(restoreIn('C10', 'L62, P35', 'the export job was removed; re-point at the C10 export operation (final proof of L62 in C9)'));

// Changed in C3: the import has committed by the time its notification is sent, so a notifier that throws is
// logged (redacted) and the run stays succeeded.
it('logs a success transport failure and leaves the import succeeded', function (string $failure) {
    prepareImports();
    Log::spy();
    $admin = User::create(['name' => 'Administrator']);

    if ($failure === 'recipients') {
        app()->instance(AdministratorResolver::class, new class implements AdministratorResolver
        {
            public function administrators(): Collection
            {
                throw new RuntimeException('Resolver down at /var/www/secret');
            }
        });
    } else {
        CapturingNotifier::install($admin);
        app()->instance(OperationNotifier::class, new class implements OperationNotifier
        {
            public function send(OperationNotification $notification, Collection $recipients): void
            {
                throw new RuntimeException('Transport failure');
            }
        });
    }

    $template = Template::factory()->create();
    $operation = importWorkbook($template, workbookPath('template-v1.xlsx'));

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($template->refresh()->current_revision_id)->toBe($operation->context['revision_id']);
    Log::shouldHaveReceived('error')->with('Failed to deliver an ODK Link template import notification.', Mockery::on(fn (array $context) => $context['operation_id'] === $operation->id && $context['exception_class'] === RuntimeException::class))->once();
})->with(['recipients', 'transport']);
