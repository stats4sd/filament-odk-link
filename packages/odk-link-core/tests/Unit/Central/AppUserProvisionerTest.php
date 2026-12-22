<?php

/*
 * C5 design, section 6.1 (P1, L91 in part): an owner's app users on ODK Central. The shared app user is made
 * the first time it is asked for and found again every time after, whatever went wrong in between; an
 * enumerator's is made once per display name. Neither is ever given a role on the project, the token is stored
 * encrypted, and no database transaction is held across a request.
 *
 * Holds the restored P1 case of the old OdkProjectServiceTest.
 */

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stats4sd\OdkLink\Core\Central\AppUserProvisioner;
use Stats4sd\OdkLink\Core\Central\CentralFailure;
use Stats4sd\OdkLink\Core\Enums\AppUserScope;
use Stats4sd\OdkLink\Core\Exceptions\AppUserRefused;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\AppUserForm;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

function sharedAppUser(Team $team): AppUser
{
    return app(AppUserProvisioner::class)->shared($team);
}

/** @param  array<Form>  $forms */
function enumeratorAppUser(Team $team, string $displayName, array $forms = []): AppUser
{
    return app(AppUserProvisioner::class)->enumerator($team, $displayName, $forms);
}

beforeEach(function () {
    config()->set('odk-link.odk.platform_project_id', null);
    $this->central = (new FakeOdkCentral)->fake();
    $this->team = Team::factory()->create(['name' => 'Synthetic Team']);
});

describe('the shared app user', function () {
    // Restored from OdkProjectServiceTest "createProjectAppUser creates the app user without giving it a role on the project" (P1).
    it('creates the app user without giving it a role on the project', function () {
        $appUser = sharedAppUser($this->team);

        $project = Project::query()->where('owner_id', $this->team->id)->sole();

        expect($appUser->scope)->toBe(AppUserScope::Owner)
            ->and($appUser->project_id)->toBe($project->id)
            ->and($appUser->display_name)->toBe('Shared access')
            ->and($appUser->central_id)->toBeInt()
            ->and($appUser->revoked_at)->toBeNull()
            ->and($this->central->requests('POST', "/projects/{$project->central_project_id}/app-users"))->toHaveCount(1)
            ->and($this->central->projectRolesOf($project->central_project_id, $appUser->central_id))->toBe([])
            ->and($this->central->requests('*', '/projects/*/assignments*'))->toBe([])
            ->and(array_column(appUsersOnCentral($project), 'displayName', 'id'))->toBe([$appUser->central_id => 'Shared access']);
    });

    it('makes the owner\'s project on the way when it has none', function () {
        sharedAppUser($this->team);

        expect($this->central->requests('POST', '/projects'))->toHaveCount(1)
            ->and(Project::query()->where('owner_id', $this->team->id)->sole()->central_project_id)->toBeInt();
    });

    it('gives one shared app user for two calls, and creates nothing on the second', function () {
        $first = sharedAppUser($this->team);

        $sent = centralRequestsDuring($this->central, function () use (&$second) {
            $second = sharedAppUser($this->team);
        });

        $project = $first->project;

        expect($second->is($first))->toBeTrue()
            ->and($second->central_id)->toBe($first->central_id)
            ->and($sent)->toBe(["GET /projects/{$project->central_project_id}", "GET /projects/{$project->central_project_id}/app-users"])
            ->and(AppUser::query()->count())->toBe(1)
            ->and(appUsersOnCentral($project))->toHaveCount(1);
    });

    it('names the shared app user from odk.shared_app_user_name', function (mixed $configured, string $expected) {
        config()->set('odk-link.odk.shared_app_user_name', $configured);

        expect(sharedAppUser($this->team)->display_name)->toBe($expected);
    })->with([
        'set' => ['Team tablets', 'Team tablets'],
        'blank' => ['  ', 'Shared access'],
        'missing from a published config' => [null, 'Shared access'],
    ]);

    it('adopts the app user Central made when the answer was lost, without a second POST, and stores the listed token', function () {
        $this->central->loseAnswerOf('POST', '/projects/*/app-users');

        $appUser = sharedAppUser($this->team);

        $onCentral = appUsersOnCentral($appUser->project);

        expect($onCentral)->toHaveCount(1)
            ->and($appUser->central_id)->toBe($onCentral[0]['id'])
            ->and($appUser->token)->toBe($onCentral[0]['token'])
            ->and($this->central->requests('POST', '/projects/*/app-users'))->toHaveCount(1)
            ->and($this->central->requests('GET', '/projects/*/app-users'))->toHaveCount(3);
    });

    it('adopts the app user Central already has when the local write was lost', function (Closure $localRow) {
        $project = projectOnCentral($this->team);
        $left = appUserLeftOnCentral($project, 'Shared access');
        $localRow($project);

        $appUser = sharedAppUser($this->team);

        expect($appUser->central_id)->toBe($left['id'])
            ->and($appUser->token)->toBe($left['token'])
            // The one POST is the test's own, standing for the call that crashed.
            ->and($this->central->requests('POST', '/projects/*/app-users'))->toHaveCount(1)
            ->and(AppUser::query()->count())->toBe(1);
    })->with([
        'the row was written before the crash' => [fn (Project $project) => AppUser::factory()->shared()->create(['project_id' => $project->id, 'display_name' => 'Shared access'])],
        'no row was written' => [fn () => null],
    ]);

    it('fails with the outcome unknown when a create was not answered and the app user is not there, and the next call makes it', function (Closure $arrange) {
        $arrange($this->central);

        expect(fn () => sharedAppUser($this->team))
            ->toThrow(fn (CentralRequestFailed $failed) => expect($failed->outcomeUnknown)->toBeTrue()->and($failed->method)->toBe('POST'))
            ->and($this->central->requests('POST', '/projects/*/app-users'))->toHaveCount(1)
            ->and(AppUser::query()->sole()->central_id)->toBeNull();

        $appUser = sharedAppUser($this->team);

        expect($appUser->central_id)->toBeInt()
            ->and(AppUser::query()->count())->toBe(1)
            ->and(appUsersOnCentral($appUser->project))->toHaveCount(1);
    })->with([
        'the create never arrived' => [fn (FakeOdkCentral $central) => $central->timeOutNext('POST', '/projects/*/app-users')],
        'the create was answered 503' => [fn (FakeOdkCentral $central) => $central->failNext('POST', '/projects/*/app-users', 503)],
        'the create arrived, and the read after it failed too' => [function (FakeOdkCentral $central) {
            $central->loseAnswerOf('POST', '/projects/*/app-users');
            $central->duringNext('POST', '/projects/*/app-users', fn () => $central->failNext('GET', '/projects/*/app-users', 500));
        }],
    ]);

    it('does not look for the app user again after a create ODK Central refused', function () {
        $this->central->failNext('POST', '/projects/*/app-users', 403, 403.1, 'The authentication you provided does not have rights to perform that action.');

        expect(fn () => sharedAppUser($this->team))
            ->toThrow(fn (CentralRequestFailed $failed) => expect($failed->failure)->toBe(CentralFailure::Forbidden))
            ->and($this->central->requests('GET', '/projects/*/app-users'))->toHaveCount(1);
    });

    it('uses the highest id when ODK Central has more than one unrecorded app user with the name, and logs ids only', function () {
        $project = projectOnCentral($this->team);
        $lower = appUserLeftOnCentral($project, 'Shared access');
        $higher = appUserLeftOnCentral($project, 'Shared access');
        Log::spy();

        $appUser = sharedAppUser($this->team);

        expect($appUser->central_id)->toBe($higher['id'])
            ->and(appUsersOnCentral($project))->toHaveCount(2)
            ->and($this->central->requests('DELETE'))->toBe([]);

        Log::shouldHaveReceived('warning')->once()->with(
            'ODK Central has more than one unrecorded app user with one display name. The highest id is used.',
            ['central_project_id' => $project->central_project_id, 'used' => $higher['id'], 'unused' => [$lower['id']]],
        );
    });

    it('does not adopt an app user with another name, or one a row of the project already holds', function () {
        $project = projectOnCentral($this->team);
        appUserLeftOnCentral($project, 'Someone Else');
        $held = finishedAppUser($project, 'Shared access');

        $appUser = sharedAppUser($this->team);

        expect($appUser->central_id)->not->toBe($held->central_id)
            ->and(array_column(appUsersOnCentral($project), 'displayName'))->toBe(['Someone Else', 'Shared access', 'Shared access']);
    });

    it('replaces an app user that ODK Central no longer accepts', function (Closure $revokeByHand) {
        $project = projectOnCentral($this->team);
        $form = accessForm($this->central, $project, 'synthetic_form', published: false);
        $first = sharedAppUser($this->team);
        $revokeByHand($this->central, $project, $first);

        $second = sharedAppUser($this->team);

        $first->refresh();

        expect($second->is($first))->toBeFalse()
            ->and($second->central_id)->not->toBe($first->central_id)
            ->and($second->revoked_at)->toBeNull()
            ->and($first->revoked_at)->not->toBeNull()
            ->and($first->getRawOriginal('token'))->toBeNull()
            ->and(formsWantedFor($first))->toBe([])
            ->and(formsWantedFor($second))->toBe([$form->id])
            ->and(AppUser::query()->where('scope', AppUserScope::Owner)->whereNull('revoked_at')->count())->toBe(1);
    })->with([
        'it was deleted there' => [fn (FakeOdkCentral $central, Project $project, AppUser $appUser) => centralApi()->delete("/projects/{$project->central_project_id}/app-users/{$appUser->central_id}")],
        'its access was revoked there, and it is still listed' => [fn (FakeOdkCentral $central, Project $project, AppUser $appUser) => $central->endAppUserSession($appUser->central_id)],
    ]);

    it('gives the app user every form of the owner, and assigns the published ones', function () {
        $project = projectOnCentral($this->team);
        $published = accessForm($this->central, $project, 'published_form');
        $unpublished = accessForm($this->central, $project, 'unpublished_form', published: false);
        $otherOwners = Form::factory()->create();

        $appUser = sharedAppUser($this->team);

        $stamps = AppUserForm::query()->where('app_user_id', $appUser->id)->pluck('central_assigned_at', 'form_id');

        expect(formsWantedFor($appUser))->toBe([$published->id, $unpublished->id])
            ->and(AppUserForm::query()->where('form_id', $otherOwners->id)->count())->toBe(0)
            ->and(assignedOnCentral($project, $published))->toBe([$appUser->central_id])
            ->and($stamps[$published->id])->not->toBeNull()
            ->and($stamps[$unpublished->id])->toBeNull()
            ->and($this->central->formRolesOf($project->central_project_id, 'published_form', $appUser->central_id))->toBe(['app-user'])
            ->and($this->central->projectRolesOf($project->central_project_id, $appUser->central_id))->toBe([]);
    });

    it('asks nothing about a form that is already recorded as assigned', function () {
        $project = projectOnCentral($this->team);
        accessForm($this->central, $project, 'published_form');
        sharedAppUser($this->team);

        $sent = centralRequestsDuring($this->central, fn () => sharedAppUser($this->team));

        expect($sent)->toBe(["GET /projects/{$project->central_project_id}", "GET /projects/{$project->central_project_id}/app-users"]);
    });

    it('stores the token encrypted and keeps it out of the model\'s array and JSON', function () {
        $appUser = sharedAppUser($this->team);

        $token = appUsersOnCentral($appUser->project)[0]['token'];
        $stored = DB::table('odk_app_users')->where('id', $appUser->id)->value('token');

        expect($stored)->not->toBe($token)
            ->and($stored)->not->toContain($token)
            ->and(Crypt::decryptString($stored))->toBe($token)
            ->and($appUser->toArray())->not->toHaveKey('token')
            ->and($appUser->toJson())->not->toContain($token)
            ->and(json_encode($appUser->fresh()->load('project')))->not->toContain($token);
    });

    it('refuses an inactive owner before anything is sent or written', function () {
        $this->team->update(['archived_at' => now()]);

        expect(fn () => sharedAppUser($this->team))->toThrow(OwnerInactive::class)
            ->and($this->central->requests())->toBe([])
            ->and(Project::query()->count())->toBe(0)
            ->and(AppUser::query()->count())->toBe(0);
    });

    it('refuses with the precondition of the check, and writes nothing, when ODK Central is not configured', function () {
        config()->set('odk-link.odk.url', null);

        expect(fn () => sharedAppUser($this->team))
            ->toThrow(fn (MissingPrecondition $missing) => expect($missing->preconditionCode())->toBe('central.url'))
            ->and($this->central->requests())->toBe([])
            ->and(AppUser::query()->count())->toBe(0);
    });

    it('has no transaction open during any request', function () {
        $project = projectOnCentral($this->team);
        accessForm($this->central, $project, 'published_form');
        $suiteLevel = DB::transactionLevel();
        $levels = [];
        $watch = function () use (&$levels) {
            $levels[] = DB::transactionLevel();
        };
        $this->central
            ->duringNext('GET', '/projects/*/app-users', $watch)
            ->duringNext('POST', '/projects/*/app-users', $watch)
            ->duringNext('GET', '/projects/*/forms/*/assignments/app-user', $watch)
            ->duringNext('POST', '/projects/*/forms/*/assignments/app-user/*', $watch);

        sharedAppUser($this->team);

        expect($levels)->toBe(array_fill(0, 4, $suiteLevel));
    });
});

describe('an enumerator\'s app user', function () {
    it('creates an app user with the given forms only, and no role on the project', function () {
        $project = projectOnCentral($this->team);
        $given = accessForm($this->central, $project, 'given_form');
        $notGiven = accessForm($this->central, $project, 'not_given_form');

        $appUser = enumeratorAppUser($this->team, 'Synthetic Enumerator', [$given]);

        expect($appUser->scope)->toBe(AppUserScope::Enumerator)
            ->and($appUser->display_name)->toBe('Synthetic Enumerator')
            ->and($appUser->central_id)->toBeInt()
            ->and(formsWantedFor($appUser))->toBe([$given->id])
            ->and(assignedOnCentral($project, $given))->toBe([$appUser->central_id])
            ->and(assignedOnCentral($project, $notGiven))->toBe([])
            ->and($this->central->projectRolesOf($project->central_project_id, $appUser->central_id))->toBe([])
            ->and(array_column(appUsersOnCentral($project), 'displayName'))->toBe(['Synthetic Enumerator']);
    });

    it('creates an app user that reaches nothing when no form is given', function () {
        $project = projectOnCentral($this->team);
        $form = accessForm($this->central, $project, 'synthetic_form');

        $sent = centralRequestsDuring($this->central, function () use (&$appUser) {
            $appUser = enumeratorAppUser($this->team, 'Synthetic Enumerator');
        });

        expect(formsWantedFor($appUser))->toBe([])
            ->and(array_filter($sent, fn (string $request) => str_contains($request, '/assignments')))->toBe([])
            ->and(assignedOnCentral($project, $form))->toBe([]);
    });

    it('refuses a display name a live app user of the project has, and creates nothing', function (Closure $taken) {
        $project = projectOnCentral($this->team);
        $taken($project);
        $rows = AppUser::query()->count();
        $onCentral = count(appUsersOnCentral($project));

        expect(fn () => enumeratorAppUser($this->team, 'Synthetic Enumerator'))
            ->toThrow(fn (AppUserRefused $refused) => expect($refused->reason())->toBe('display_name_taken'))
            ->and(AppUser::query()->count())->toBe($rows)
            ->and(appUsersOnCentral($project))->toHaveCount($onCentral);
    })->with([
        'a finished enumerator' => [fn (Project $project) => finishedAppUser($project, 'Synthetic Enumerator')],
        'the shared app user' => [fn (Project $project) => finishedAppUser($project, 'Synthetic Enumerator', AppUserScope::Owner)],
        'the shared app user, not yet finished' => [fn (Project $project) => AppUser::factory()->shared()->create(['project_id' => $project->id, 'display_name' => 'Synthetic Enumerator'])],
    ]);

    it('lets the name of a revoked app user, or of another project\'s, be used again', function () {
        $project = projectOnCentral($this->team);
        AppUser::factory()->revoked()->create(['project_id' => $project->id, 'display_name' => 'Synthetic Enumerator']);
        finishedAppUser(projectOnCentral(Team::factory()->create()), 'Synthetic Enumerator');

        $appUser = enumeratorAppUser($this->team, 'Synthetic Enumerator');

        expect($appUser->central_id)->toBeInt()
            ->and($appUser->revoked_at)->toBeNull();
    });

    it('resumes an unfinished app user with the name, adopting the one ODK Central made for it', function () {
        $project = projectOnCentral($this->team);
        $form = accessForm($this->central, $project, 'synthetic_form');
        $unfinished = AppUser::factory()->create(['project_id' => $project->id, 'display_name' => 'Synthetic Enumerator']);
        $left = appUserLeftOnCentral($project, 'Synthetic Enumerator');

        $appUser = enumeratorAppUser($this->team, 'Synthetic Enumerator', [$form]);

        expect($appUser->is($unfinished))->toBeTrue()
            ->and($appUser->central_id)->toBe($left['id'])
            ->and($appUser->token)->toBe($left['token'])
            ->and(appUsersOnCentral($project))->toHaveCount(1)
            ->and(AppUser::query()->count())->toBe(1)
            ->and(assignedOnCentral($project, $form))->toBe([$left['id']]);
    });

    it('does not adopt an app user whose access was revoked on ODK Central', function () {
        $project = projectOnCentral($this->team);
        $left = appUserLeftOnCentral($project, 'Synthetic Enumerator');
        $this->central->endAppUserSession($left['id']);

        $appUser = enumeratorAppUser($this->team, 'Synthetic Enumerator');

        expect($appUser->central_id)->not->toBe($left['id'])
            ->and($appUser->token)->toBeString();
    });
});
