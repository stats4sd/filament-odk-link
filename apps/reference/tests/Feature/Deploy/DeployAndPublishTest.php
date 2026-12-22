<?php

use App\Listeners\WriteTeamNameIntoClosingNote;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\ReferenceUsersSeeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Stats4sd\OdkLink\Core\Actions\CreateForm;
use Stats4sd\OdkLink\Core\Actions\CreateTemplate;
use Stats4sd\OdkLink\Core\Actions\DeployDraft;
use Stats4sd\OdkLink\Core\Actions\DeployOwnerDrafts;
use Stats4sd\OdkLink\Core\Actions\DownloadBuildFile;
use Stats4sd\OdkLink\Core\Actions\ImportTemplate;
use Stats4sd\OdkLink\Core\Actions\PublishForm;
use Stats4sd\OdkLink\Core\Actions\ReadDraftCredential;
use Stats4sd\OdkLink\Core\Actions\ReadFormState;
use Stats4sd\OdkLink\Core\Actions\SetAttachmentChoiceList;
use Stats4sd\OdkLink\Core\Actions\SetAttachmentFile;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Forms\FormStatus;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookUpload;
use Stats4sd\OdkLink\Core\Jobs\DeployDraftJob;
use Stats4sd\OdkLink\Core\Jobs\PublishFormJob;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Tests\Support\FakedCentral;
use Tests\Support\PassingWorkbookChecker;

use function Pest\Laravel\artisan;

/*
 * Sending a team's form to ODK Central from this app, on the four seeded profiles: who may deploy a draft,
 * publish, deploy every draft of the team and download a build's workbook. For the Reference Team the
 * manager is the allowed actor, the member the denied one, and the panel admin another team's user; the
 * platform admin sees every team's forms and sends none (the read-only admin pattern, D27–28).
 *
 * ODK Central is faked by this app's own `FakedCentral`, and the queue is synchronous, so a start that is
 * allowed runs its job to the end.
 */

beforeEach(function () {
    Storage::fake(config('odk-link.storage.disk'));
    // An import needs its workbook checked: the check is stood in for, and only the deploy reaches the fake.
    PassingWorkbookChecker::install();
    artisan('odk-link:install-languages')->assertSuccessful();
    Language::query()->firstOrCreate(['tag' => 'fr-SN'], ['name' => 'French (Senegal)']);
    $this->central = FakedCentral::install();
});

function deployingTeam(string $name = ReferenceUsersSeeder::ReferenceTeam): Team
{
    return Team::query()->where('name', $name)->sole();
}

/** A form of the team that builds: the synthetic template, with every file it names supplied. */
function buildableTeamForm(Team $team): Form
{
    $system = Actor::system('reference test');
    $fixtures = base_path('vendor/stats4sd/odk-link-core/tests/fixtures/workbooks');

    $template = app(CreateTemplate::class)->handle($system, 'Household survey');
    app(ImportTemplate::class)->handle($system, $template, new WorkbookUpload("{$fixtures}/template-v1.xlsx", 'template-v1.xlsx'));

    foreach (TemplateAttachment::query()->where('template_id', $template->id)->orderBy('id')->get() as $attachment) {
        if ($attachment->name === 'villages.csv') {
            $districts = ChoiceList::query()->where('template_id', $template->id)->whereNull('owner_id')->where('list_name', 'district')->sole();
            app(SetAttachmentChoiceList::class)->handle($system, $attachment, $districts);

            continue;
        }

        app(SetAttachmentFile::class)->handle($system, $attachment, "{$fixtures}/attachments/logo.png", $attachment->name);
    }

    return app(CreateForm::class)->handle($system, $template->refresh(), $team);
}

/** Whether the closure ran, or the package refused the actor. */
function maySend(Closure $attempt): bool
{
    try {
        $attempt();

        return true;
    } catch (AccessDenied) {
        return false;
    }
}

dataset('profiles that send the Reference Team\'s forms', [
    // The read-only admin pattern: a member of the team, and still not allowed to send its forms.
    'the platform admin' => [ReferenceUsersSeeder::PlatformAdminEmail, false],
    'a panel admin, of another team' => [ReferenceUsersSeeder::PanelAdminEmail, false],
    'the team\'s manager' => [ReferenceUsersSeeder::TeamManagerEmail, true],
    'a team member' => [ReferenceUsersSeeder::TeamMemberEmail, false],
]);

it('lets the team\'s manager, and nobody else, start a deploy or a publish of the team\'s form', function (string $action, string $job, OperationType $type, string $email, bool $expected) {
    $user = seededUser($email);
    $form = buildableTeamForm(deployingTeam());
    Queue::fake();

    $may = maySend(fn () => app($action)->handle(Actor::user($user), $form));

    expect($may)->toBe($expected)
        ->and(Operation::query()->where('type', $type->value)->where('subject_id', $form->id)->pluck('requested_by')->all())->toBe($expected ? [$user->id] : [])
        // Nothing is resolved or sent in the request: the job does that.
        ->and($this->central->requests())->toBe([])
        ->and(FormBuild::query()->count())->toBe(0);

    $expected ? Queue::assertPushed($job, 1) : Queue::assertNothingPushed();
})->with([
    'a deploy' => [DeployDraft::class, DeployDraftJob::class, OperationType::Deploy],
    'a publish' => [PublishForm::class, PublishFormJob::class, OperationType::Publish],
])->with('profiles that send the Reference Team\'s forms');

it('lets the team\'s manager, and nobody else, deploy every draft of the team', function (string $email, bool $expected) {
    $user = seededUser($email);
    $team = deployingTeam();
    $form = buildableTeamForm($team);
    Queue::fake();

    $result = null;
    $may = maySend(function () use (&$result, $user, $team) {
        $result = app(DeployOwnerDrafts::class)->handle(Actor::user($user), $team);
    });

    expect($may)->toBe($expected)
        ->and(Operation::query()->where('type', OperationType::Deploy->value)->pluck('subject_id')->all())->toBe($expected ? [$form->id] : [])
        ->and($result?->started[0]->context['batch'] ?? null)->toBe($result?->batch)
        ->and($this->central->requests())->toBe([]);
})->with('profiles that send the Reference Team\'s forms');

it('does not let a team\'s manager send the forms of another team', function () {
    $manager = seededUser(ReferenceUsersSeeder::TeamManagerEmail);
    $secondTeam = deployingTeam(ReferenceUsersSeeder::SecondTeam);
    $theirs = buildableTeamForm($secondTeam);

    $may = [
        'deploy' => maySend(fn () => app(DeployDraft::class)->handle(Actor::user($manager), $theirs)),
        'publish' => maySend(fn () => app(PublishForm::class)->handle(Actor::user($manager), $theirs)),
        'every draft' => maySend(fn () => app(DeployOwnerDrafts::class)->handle(Actor::user($manager), $secondTeam)),
    ];

    expect($may)->toBe(['deploy' => false, 'publish' => false, 'every draft' => false])
        ->and(Operation::query()->whereIn('type', [OperationType::Deploy->value, OperationType::Publish->value])->count())->toBe(0)
        ->and($this->central->requests())->toBe([]);
});

it('sends the manager\'s form to the team\'s own project as a draft, and then publishes it', function () {
    $manager = seededUser(ReferenceUsersSeeder::TeamManagerEmail);
    $team = deployingTeam();
    $form = buildableTeamForm($team);

    $deploy = app(DeployDraft::class)->handle(Actor::user($manager), $form)->refresh();

    $project = Project::query()->where('owner_key', $team->id)->sole();
    $build = FormBuild::query()->sole();
    $draft = $this->central->forms((int) $project->central_project_id)[$form->central_form_id]['draft'];
    $credential = app(ReadDraftCredential::class)->handle(Actor::user($manager), $form->refresh());

    expect($deploy->status)->toBe(OperationStatus::Succeeded)
        ->and($form->draft_build_id)->toBe($build->id)
        ->and($draft['version'])->toBe($build->central_version)
        ->and(array_keys(array_filter($draft['attachments'], fn (?string $bytes) => $bytes !== null)))->toEqualCanonicalizing(['farms.csv', 'logo.png', 'villages.csv'])
        ->and($credential->serverUrl())->toBe(FakedCentral::Url."/v1/test/{$draft['draftToken']}/projects/{$project->central_project_id}/forms/{$form->central_form_id}/draft")
        ->and(app(ReadFormState::class)->handle(Actor::user($manager), $form)->status())->toBe(FormStatus::DraftReady);

    $publish = app(PublishForm::class)->handle(Actor::user($manager), $form)->refresh();
    $onCentral = $this->central->forms((int) $project->central_project_id)[$form->central_form_id];

    expect($publish->status)->toBe(OperationStatus::Succeeded)
        ->and($onCentral['versions'])->toBe([$build->central_version])
        ->and($onCentral['draft']['version'])->toBe($build->central_version)
        ->and($form->refresh()->published_build_id)->toBe($build->id)
        ->and(FormBuild::query()->count())->toBe(1)
        ->and(app(ReadFormState::class)->handle(Actor::user($manager), $form)->status())->toBe(FormStatus::Published);
});

it('lets everyone who may view the team\'s content download the workbook of a build', function (string $email) {
    $user = seededUser($email);
    $form = buildableTeamForm(deployingTeam());
    app(DeployDraft::class)->handle(Actor::system('reference test'), $form);

    $response = app(DownloadBuildFile::class)->handle(Actor::user($user), FormBuild::query()->sole());

    ob_start();
    $response->sendContent();

    // An .xlsx is a zip.
    expect(str_starts_with((string) ob_get_clean(), 'PK'))->toBeTrue();
})->with([
    'the platform admin, who changes nothing' => [ReferenceUsersSeeder::PlatformAdminEmail],
    'a panel admin, of another team' => [ReferenceUsersSeeder::PanelAdminEmail],
    'the team\'s manager' => [ReferenceUsersSeeder::TeamManagerEmail],
    'a team member' => [ReferenceUsersSeeder::TeamMemberEmail],
]);

it('refuses the workbook of a build to another team\'s manager and to a user with nothing', function () {
    seededAdmin();
    $form = buildableTeamForm(deployingTeam());
    app(DeployDraft::class)->handle(Actor::system('reference test'), $form);
    $build = FormBuild::query()->sole();
    $secondTeamManager = User::factory()->create();
    $secondTeamManager->assignRole('Team Manager');
    $secondTeamManager->teams()->attach(deployingTeam(ReferenceUsersSeeder::SecondTeam));

    expect(fn () => app(DownloadBuildFile::class)->handle(Actor::user($secondTeamManager), $build))->toThrow(AccessDenied::class)
        ->and(fn () => app(DownloadBuildFile::class)->handle(Actor::user(User::factory()->create()), $build))->toThrow(AccessDenied::class);
});

// L52: what a host listener of `BuildingForm` writes just before the build is in the build.
it('builds the team\'s form with what this app\'s BuildingForm listener wrote', function () {
    seededAdmin();
    $team = deployingTeam();
    $form = buildableTeamForm($team);
    $text = WriteTeamNameIntoClosingNote::textFor($team);

    $operation = app(DeployDraft::class)->handle(Actor::system('reference test'), $form)->refresh();
    $build = FormBuild::query()->sole();

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($text)->toContain(ReferenceUsersSeeder::ReferenceTeam)
        ->and(json_encode($build->manifest, JSON_UNESCAPED_UNICODE))->toContain($text);
});
