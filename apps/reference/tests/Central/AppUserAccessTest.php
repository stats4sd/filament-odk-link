<?php

use App\Models\Team;
use Stats4sd\OdkLink\Core\Actions\CreateEnumeratorAppUser;
use Stats4sd\OdkLink\Core\Actions\EnsureAppUser;
use Stats4sd\OdkLink\Core\Actions\EnsureProject;
use Stats4sd\OdkLink\Core\Actions\RevokeAppUser;
use Stats4sd\OdkLink\Core\Actions\SetAppUserForms;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\AssignmentsEndpoint;
use Stats4sd\OdkLink\Core\Central\FormAccess;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Project;
use Tests\Central\Support\CentralSandbox;
use Tests\Central\Support\XlsForm;

/*
 * Runbook step 1 (P1, P6): what an app user may do on ODK Central. The forms are published by the sandbox,
 * which stands in for the publish of C6, and recorded here with factories; everything else goes through the
 * package's actions. An app user's token is used for requests and never handed to an expectation.
 */

const FORM_A = 'synthetic_form_a';
const FORM_B = 'synthetic_form_b';

function accessActor(): Actor
{
    return Actor::system('central suite');
}

/**
 * A team with a project and two published forms, on ODK Central and here.
 *
 * @return array{team: Team, project: Project, projectId: int, a: Form, b: Form}
 */
function teamWithTwoPublishedForms(CentralSandbox $central): array
{
    $team = Team::factory()->create(['name' => 'Synthetic Team']);
    $project = app(EnsureProject::class)->handle(accessActor(), $team);
    $projectId = (int) $project->central_project_id;
    $central->track($projectId);

    $forms = [];

    foreach (['a' => FORM_A, 'b' => FORM_B] as $key => $xmlFormId) {
        $central->publishForm($projectId, XlsForm::small($xmlFormId));
        $forms[$key] = Form::factory()->state(['owner_id' => $team->getKey(), 'central_form_id' => $xmlFormId])->published()->create()->refresh();
    }

    return ['team' => $team, 'project' => $project, 'projectId' => $projectId, ...$forms];
}

/** @return list<string> The form ids ODK Central lists for the app user, the way ODK Collect asks. */
function formsListedFor(CentralSandbox $central, AppUser $appUser, int $projectId): array
{
    $answer = $central->asAppUser((string) $appUser->token)->get("projects/{$projectId}/formList");

    if (! $answer->successful()) {
        return ["refused with {$answer->status()}"];
    }

    preg_match_all('#<formID>([^<]+)</formID>#', $answer->body(), $found);

    return collect($found[1])->sort()->values()->all();
}

it('lets an enumerator\'s app user list, download and submit only the form it was given', function () {
    $given = teamWithTwoPublishedForms($this->central);
    $projectId = $given['projectId'];

    $enumerator = app(CreateEnumeratorAppUser::class)->handle(accessActor(), $given['team'], 'Synthetic Enumerator', [$given['a']]);
    $asEnumerator = fn () => $this->central->asAppUser((string) $enumerator->token);

    expect(formsListedFor($this->central, $enumerator, $projectId))->toBe([FORM_A])
        ->and($asEnumerator()->get("projects/{$projectId}/forms/".FORM_A.'.xml')->status())->toBe(200)
        ->and($asEnumerator()->get("projects/{$projectId}/forms/".FORM_B.'.xml')->status())->toBe(403)
        ->and($this->central->submitAsAppUser((string) $enumerator->token, $projectId, FORM_A, '1')->status())->toBe(201)
        // Recorded: on the OpenRosa submission route ODK Central refuses a form the app user was not given
        // with 401, where its REST routes answer 403.
        ->and($this->central->submitAsAppUser((string) $enumerator->token, $projectId, FORM_B, '1')->status())->toBe(401)
        ->and($this->central->submissionCount($projectId, FORM_A))->toBe(1)
        ->and($this->central->submissionCount($projectId, FORM_B))->toBe(0);
});

it('refuses an app user everything that is not filling in its forms', function () {
    $given = teamWithTwoPublishedForms($this->central);
    $projectId = $given['projectId'];
    $enumerator = app(CreateEnumeratorAppUser::class)->handle(accessActor(), $given['team'], 'Synthetic Enumerator', [$given['a']]);
    $asEnumerator = fn () => $this->central->asAppUser((string) $enumerator->token)->acceptJson();

    $statuses = [
        'list app users' => $asEnumerator()->get("projects/{$projectId}/app-users")->status(),
        'read submissions' => $asEnumerator()->get("projects/{$projectId}/forms/".FORM_A.'/submissions')->status(),
        'list the forms over REST' => $asEnumerator()->get("projects/{$projectId}/forms")->status(),
        'make an app user' => $asEnumerator()->post("projects/{$projectId}/app-users", ['displayName' => 'Synthetic Intruder'])->status(),
        'delete the project' => $asEnumerator()->delete("projects/{$projectId}")->status(),
    ];

    expect($statuses['list app users'])->toBe(403)
        ->and($statuses['read submissions'])->toBe(403)
        ->and($statuses['list the forms over REST'])->toBe(403)
        ->and($statuses['make an app user'])->toBe(403)
        ->and($statuses['delete the project'])->toBe(403)
        ->and($this->central->findProject($projectId))->not->toBeNull()
        ->and(array_column($this->central->appUsers($projectId), 'displayName'))->toBe(['Synthetic Enumerator']);
});

it('gives the shared app user every published form of its owner, and no role on the project to anyone', function () {
    $given = teamWithTwoPublishedForms($this->central);
    $projectId = $given['projectId'];

    $shared = app(EnsureAppUser::class)->handle(accessActor(), $given['team']);
    $enumerator = app(CreateEnumeratorAppUser::class)->handle(accessActor(), $given['team'], 'Synthetic Enumerator', [$given['a']]);
    $again = app(FormAccess::class)->sync($given['b']);

    expect(formsListedFor($this->central, $shared, $projectId))->toBe([FORM_A, FORM_B])
        ->and(formsListedFor($this->central, $enumerator, $projectId))->toBe([FORM_A])
        ->and($again->published)->toBeTrue()
        ->and($again->changed())->toBeFalse()
        ->and($again->unknown)->toBe([])
        // P1: the access is on each form. Neither app user holds a role on the project itself.
        ->and(array_intersect(array_column($this->central->projectAssignments($projectId), 'actorId'), [(int) $shared->central_id, (int) $enumerator->central_id]))->toBe([])
        // Both hold one and the same role on form A, the one ODK Central calls `app-user`. (Recorded: the form
        // also has an assignment ODK Central made itself when it was published, to an actor that is no app user.)
        ->and(array_unique(array_column(array_filter(
            $this->central->formAssignments($projectId, FORM_A),
            fn (array $assignment): bool => in_array($assignment['actorId'], [(int) $shared->central_id, (int) $enumerator->central_id], true),
        ), 'roleId')))->toHaveCount(1)
        ->and(app(AssignmentsEndpoint::class)->appUsersOf($projectId, FORM_A))->toEqualCanonicalizing([(int) $shared->central_id, (int) $enumerator->central_id])
        ->and(app(AssignmentsEndpoint::class)->appUsersOf($projectId, FORM_B))->toBe([(int) $shared->central_id]);
});

it('follows a change of an enumerator\'s forms on ODK Central', function () {
    $given = teamWithTwoPublishedForms($this->central);
    $projectId = $given['projectId'];
    $enumerator = app(CreateEnumeratorAppUser::class)->handle(accessActor(), $given['team'], 'Synthetic Enumerator', [$given['a']]);

    app(SetAppUserForms::class)->handle(accessActor(), $enumerator, [$given['b']]);
    $afterChange = formsListedFor($this->central, $enumerator, $projectId);
    $sentByTheSameListAgain = $this->exchanges->during(fn () => app(SetAppUserForms::class)->handle(accessActor(), $enumerator, [$given['b']]));

    expect($afterChange)->toBe([FORM_B])
        ->and($sentByTheSameListAgain)->toBe([]);
});

it('treats an assignment made twice, and one removed twice, as done', function () {
    $given = teamWithTwoPublishedForms($this->central);
    $projectId = $given['projectId'];
    $enumerator = app(CreateEnumeratorAppUser::class)->handle(accessActor(), $given['team'], 'Synthetic Enumerator');
    $actorId = (int) $enumerator->central_id;
    $assignments = app(AssignmentsEndpoint::class);

    $assignments->assign($projectId, FORM_A, $actorId);
    $assignments->assign($projectId, FORM_A, $actorId);
    $assigned = $assignments->appUsersOf($projectId, FORM_A);
    $assignments->unassign($projectId, FORM_A, $actorId);
    $assignments->unassign($projectId, FORM_A, $actorId);

    expect($assigned)->toBe([$actorId])
        ->and($assignments->appUsersOf($projectId, FORM_A))->toBe([]);
});

it('ends an app user\'s access at once when it is revoked', function () {
    $given = teamWithTwoPublishedForms($this->central);
    $projectId = $given['projectId'];
    $enumerator = app(CreateEnumeratorAppUser::class)->handle(accessActor(), $given['team'], 'Synthetic Enumerator', [$given['a']]);
    $token = (string) $enumerator->token;
    $before = $this->central->asAppUser($token)->get("projects/{$projectId}/formList")->status();

    $revoked = app(RevokeAppUser::class)->handle(accessActor(), $enumerator);
    $listAfter = $this->central->asAppUser($token)->get("projects/{$projectId}/formList")->status();
    $after = $this->central->asAppUser($token)->acceptJson()->get("projects/{$projectId}/forms/".FORM_A);
    $again = $this->exchanges->during(fn () => app(RevokeAppUser::class)->handle(accessActor(), $revoked));

    expect($before)->toBe(200)
        ->and($listAfter)->toBe(403)
        ->and([$after->status(), $after->json('code')])->toBe([403, 403.1])
        ->and($revoked->revoked_at)->not->toBeNull()
        ->and($this->central->appUsers($projectId))->toBe([])
        ->and($again)->toBe([]);
});

it('replaces the shared app user whose access was revoked on ODK Central by hand', function () {
    $given = teamWithTwoPublishedForms($this->central);
    $projectId = $given['projectId'];
    $shared = app(EnsureAppUser::class)->handle(accessActor(), $given['team']);
    // "Revoke access" in ODK Central ends the app user's session and keeps the app user.
    $this->central->dropSession((string) $shared->token);
    $listedAfterRevoking = $this->central->appUsers($projectId);

    $replacement = app(EnsureAppUser::class)->handle(accessActor(), $given['team']);

    expect($listedAfterRevoking)->toBe([['id' => (int) $shared->central_id, 'displayName' => $shared->display_name, 'hasToken' => false]])
        ->and($replacement->is($shared))->toBeFalse()
        ->and($shared->refresh()->revoked_at)->not->toBeNull()
        ->and(formsListedFor($this->central, $replacement, $projectId))->toBe([FORM_A, FORM_B]);
});
