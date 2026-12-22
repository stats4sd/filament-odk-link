<?php

use App\Models\Team;
use App\Models\User;
use Database\Seeders\ReferenceUsersSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Stats4sd\OdkLink\Core\Actions\CreateForm;
use Stats4sd\OdkLink\Core\Actions\CreateTemplate;
use Stats4sd\OdkLink\Core\Actions\DistributeTemplate;
use Stats4sd\OdkLink\Core\Actions\ImportTemplate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookUpload;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Tests\Support\PassingWorkbookChecker;

use function Pest\Laravel\artisan;

/*
 * Distribution in this app. `Team::receivesTemplate()` answers yes for every team and every team is active,
 * so a shared template reaches both seeded teams; a team's own template reaches that team only.
 */

beforeEach(function () {
    Storage::fake(config('odk-link.storage.disk'));
    // This suite has no ODK Central: an import needs its workbook checked, so the check is stood in for.
    PassingWorkbookChecker::install();
    Http::preventStrayRequests();
    artisan('odk-link:install-languages')->assertSuccessful();
    // The core's template workbook has a column for Senegalese French, which no install adds by itself.
    Language::query()->firstOrCreate(['tag' => 'fr-SN'], ['name' => 'French (Senegal)']);
});

function distributableTemplate(?Team $owner = null): Template
{
    $template = app(CreateTemplate::class)->handle(Actor::system('reference test'), 'Household survey', $owner);
    $operation = app(ImportTemplate::class)->handle(
        Actor::system('reference test'),
        $template,
        new WorkbookUpload(base_path('vendor/stats4sd/odk-link-core/tests/fixtures/workbooks/template-v1.xlsx'), 'template-v1.xlsx'),
    );

    expect($operation->refresh()->status)->toBe(OperationStatus::Succeeded, json_encode($operation->context['issues'] ?? []));

    return $template->refresh();
}

function referenceTeam(string $name): Team
{
    return Team::query()->where('name', $name)->sole();
}

it('gives every team a form of a shared template, with one selection per module, and deploys nothing', function () {
    $admin = seededAdmin();
    $template = distributableTemplate();
    $teams = [referenceTeam(ReferenceUsersSeeder::ReferenceTeam), referenceTeam(ReferenceUsersSeeder::SecondTeam)];

    $result = app(DistributeTemplate::class)->handle(Actor::user($admin), $template);
    $again = app(DistributeTemplate::class)->handle(Actor::user($admin), $template);

    $forms = Form::query()->orderBy('owner_id')->get();

    expect($forms->pluck('owner_id')->all())->toBe([$teams[0]->id, $teams[1]->id])
        ->and($result->created)->toEqualCanonicalizing($forms->modelKeys())
        ->and([$result->existing, $result->notEligible, $result->inactive])->toBe([0, 0, 0])
        ->and([$again->created, $again->existing])->toBe([[], 2])
        ->and($forms->every(fn (Form $form) => $form->template_id === $template->id && $form->title === 'Household survey' && $form->deployed_revision_id === null))->toBeTrue()
        ->and($forms[0]->formModules()->orderBy('position')->get()->map(fn ($selection) => [$selection->module->key, $selection->included])->all())
        ->toBe([['household', true], ['crops', true], ['livelihoods', true], ['closing', true]]);
});

it('gives a team\'s own template to that team only, and refuses it to the other team', function () {
    seededAdmin();
    $team = referenceTeam(ReferenceUsersSeeder::ReferenceTeam);
    $otherTeam = referenceTeam(ReferenceUsersSeeder::SecondTeam);
    $manager = User::query()->where('email', ReferenceUsersSeeder::TeamManagerEmail)->sole();
    $template = distributableTemplate($team);

    $result = app(DistributeTemplate::class)->handle(Actor::user($manager), $template);

    expect($result->created)->toHaveCount(1)
        ->and(Form::query()->pluck('owner_id')->all())->toBe([$team->id])
        ->and(fn () => app(CreateForm::class)->handle(Actor::system('reference test'), $template, $otherTeam))->toThrow(OwnerMismatch::class)
        ->and(Form::query()->count())->toBe(1);
});

it('lets a team manager make the team\'s form of a shared template, and nobody make another team\'s', function () {
    seededAdmin();
    $template = distributableTemplate();
    $team = referenceTeam(ReferenceUsersSeeder::ReferenceTeam);
    $otherTeam = referenceTeam(ReferenceUsersSeeder::SecondTeam);
    $manager = User::query()->where('email', ReferenceUsersSeeder::TeamManagerEmail)->sole();
    $member = User::query()->where('email', ReferenceUsersSeeder::TeamMemberEmail)->sole();

    expect(fn () => app(CreateForm::class)->handle(Actor::user($member), $template, $team))->toThrow(AccessDenied::class)
        ->and(fn () => app(CreateForm::class)->handle(Actor::user($manager), $template, $otherTeam))->toThrow(AccessDenied::class)
        ->and(fn () => app(DistributeTemplate::class)->handle(Actor::user($manager), $template))->toThrow(AccessDenied::class)
        ->and(Form::query()->count())->toBe(0);

    $form = app(CreateForm::class)->handle(Actor::user($manager), $template, $team);

    expect($form->owner_id)->toBe($team->id)
        ->and(Form::query()->count())->toBe(1);
});
