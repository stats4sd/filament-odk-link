<?php

use App\Models\Team;
use Database\Seeders\ReferenceUsersSeeder;
use Filament\Notifications\BroadcastNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Stats4sd\OdkLink\Core\Actions\CreateTemplate;
use Stats4sd\OdkLink\Core\Actions\DistributeTemplate;
use Stats4sd\OdkLink\Core\Actions\ImportTemplate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\CentralWorkbookChecker;
use Stats4sd\OdkLink\Core\Central\WorkbookChecker;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookUpload;
use Stats4sd\OdkLink\Core\Jobs\ImportTemplateJob;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Tests\Support\PassingWorkbookChecker;

use function Pest\Laravel\artisan;

/*
 * Templates in this app, on the four seeded profiles: who may create one, import a workbook into it and
 * distribute it, and one import that travels through the database queue to a worker.
 */

beforeEach(function () {
    Storage::fake(config('odk-link.storage.disk'));
    // This suite has no ODK Central: an import needs its workbook checked, so the check is stood in for.
    PassingWorkbookChecker::install();
    artisan('odk-link:install-languages')->assertSuccessful();
    // The core's template workbook has a column for Senegalese French, which no install adds by itself.
    Language::query()->firstOrCreate(['tag' => 'fr-SN'], ['name' => 'French (Senegal)']);
});

/** The first version of the core's template workbook, as an upload. */
function templateWorkbook(string $name = 'template-v1.xlsx'): WorkbookUpload
{
    return new WorkbookUpload(base_path("vendor/stats4sd/odk-link-core/tests/fixtures/workbooks/{$name}"), $name);
}

/** A shared template with the workbook imported, made by the system so no profile is involved. */
function importedSharedTemplate(): Template
{
    $template = app(CreateTemplate::class)->handle(Actor::system('reference test'), 'Household survey');
    $operation = app(ImportTemplate::class)->handle(Actor::system('reference test'), $template, templateWorkbook());

    expect($operation->refresh()->status)->toBe(OperationStatus::Succeeded, json_encode($operation->context['issues'] ?? []));

    return $template->refresh();
}

/** Whether the closure ran, or the package refused the actor. */
function mayDo(Closure $attempt): bool
{
    try {
        $attempt();

        return true;
    } catch (AccessDenied) {
        return false;
    }
}

it('lets only the platform admin create, import and distribute a shared template', function (string $email, bool $expected) {
    $user = seededUser($email);
    $existing = importedSharedTemplate();

    $may = [
        'create' => mayDo(fn () => app(CreateTemplate::class)->handle(Actor::user($user), 'A new shared template')),
        'import' => mayDo(fn () => app(ImportTemplate::class)->handle(Actor::user($user), $existing, templateWorkbook('template-v2.xlsx'))),
        'distribute' => mayDo(fn () => app(DistributeTemplate::class)->handle(Actor::user($user), $existing)),
    ];

    expect($may)->toBe(['create' => $expected, 'import' => $expected, 'distribute' => $expected])
        ->and(Template::query()->count())->toBe($expected ? 2 : 1)
        ->and($existing->revisions()->count())->toBe($expected ? 2 : 1)
        ->and($existing->forms()->count())->toBe($expected ? 2 : 0);
})->with([
    'the platform admin' => [ReferenceUsersSeeder::PlatformAdminEmail, true],
    'a panel admin, who only views' => [ReferenceUsersSeeder::PanelAdminEmail, false],
    'a team manager' => [ReferenceUsersSeeder::TeamManagerEmail, false],
    'a team member' => [ReferenceUsersSeeder::TeamMemberEmail, false],
]);

it('lets a team manager, and nobody else, create and import a template of the manager\'s own team', function (string $email, bool $expected) {
    $user = seededUser($email);
    $team = Team::query()->where('name', ReferenceUsersSeeder::ReferenceTeam)->sole();
    $existing = app(CreateTemplate::class)->handle(Actor::system('reference test'), 'The team\'s own survey', $team);

    $may = [
        'create' => mayDo(fn () => app(CreateTemplate::class)->handle(Actor::user($user), 'Another survey of the team', $team)),
        'import' => mayDo(fn () => app(ImportTemplate::class)->handle(Actor::user($user), $existing, templateWorkbook())),
    ];

    expect($may)->toBe(['create' => $expected, 'import' => $expected])
        ->and(Template::query()->where('owner_id', $team->id)->count())->toBe($expected ? 2 : 1)
        ->and($existing->refresh()->current_revision_id === null)->toBe(! $expected);
})->with([
    // The read-only admin pattern: a member of the team, and still not allowed to change its content.
    'the platform admin' => [ReferenceUsersSeeder::PlatformAdminEmail, false],
    'a panel admin of another team' => [ReferenceUsersSeeder::PanelAdminEmail, false],
    'the team\'s manager' => [ReferenceUsersSeeder::TeamManagerEmail, true],
    'a team member' => [ReferenceUsersSeeder::TeamMemberEmail, false],
]);

it('imports a workbook through the database queue when a worker takes the job', function () {
    config()->set('queue.default', 'database');
    $admin = seededAdmin();
    $template = app(CreateTemplate::class)->handle(Actor::user($admin), 'Household survey');

    $operation = app(ImportTemplate::class)->handle(Actor::user($admin), $template, templateWorkbook());

    // The request has returned: the workbook is stored and the import waits for a worker.
    expect($operation->status)->toBe(OperationStatus::Queued)
        ->and($operation->requested_by)->toBe($admin->id)
        ->and(DB::table('jobs')->pluck('payload')->map(fn (string $payload) => json_decode($payload)->displayName)->all())->toBe([ImportTemplateJob::class])
        ->and($template->refresh()->current_revision_id)->toBeNull()
        ->and($template->modules()->count())->toBe(0);

    artisan('queue:work', ['--once' => true])->assertSuccessful();

    $operation->refresh();

    expect($operation->status)->toBe(OperationStatus::Succeeded, json_encode($operation->errors))
        // The import's job is gone. The one left is the broadcast telling the requester it finished.
        ->and(DB::table('jobs')->pluck('payload')->map(fn (string $payload) => json_decode($payload)->displayName)->all())->toBe([BroadcastNotification::class])
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and($template->refresh()->current_revision_id)->toBe($operation->context['revision_id'])
        ->and($template->currentRevision->created_by)->toBe($admin->id)
        ->and($template->modules()->orderBy('position')->pluck('key')->all())->toBe(['household', 'crops', 'livelihoods', 'closing'])
        ->and(Operation::query()->count())->toBe(1);
});

it('fails an import, and leaves the template without a revision, while ODK Central is not configured', function () {
    Http::fake();
    // The shipped checker, as the app runs it: this suite's environment leaves ODK_URL unset.
    app()->forgetInstance(WorkbookChecker::class);
    $template = app(CreateTemplate::class)->handle(Actor::system('reference test'), 'Household survey');

    $operation = app(ImportTemplate::class)->handle(Actor::system('reference test'), $template, templateWorkbook())->refresh();

    expect(config('odk-link.odk.url'))->toBeEmpty()
        ->and(app(WorkbookChecker::class))->toBeInstanceOf(CentralWorkbookChecker::class)
        ->and($operation->status)->toBe(OperationStatus::Failed)
        ->and($operation->failure_code)->toBe('central_check_unavailable')
        ->and($operation->errors[0]['params'])->toBe(['reason' => 'not_configured'])
        ->and($template->refresh()->current_revision_id)->toBeNull()
        ->and($template->modules()->count())->toBe(0);

    Http::assertNothingSent();
});
