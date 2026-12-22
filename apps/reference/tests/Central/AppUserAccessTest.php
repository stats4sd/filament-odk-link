<?php

use App\Models\Team;
use Stats4sd\OdkLink\Core\Actions\CreateEnumeratorAppUser;
use Stats4sd\OdkLink\Core\Actions\EnsureAppUser;
use Stats4sd\OdkLink\Core\Actions\RevokeAppUser;
use Stats4sd\OdkLink\Core\Actions\SetAppUserForms;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\AssignmentsEndpoint;
use Stats4sd\OdkLink\Core\Central\FormAccess;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Tests\Central\Support\CentralSandbox;
use Tests\Central\Support\TeamForms;

/*
 * Runbook step 1 (P1, P6, L91): what an app user may do on ODK Central. Everything goes through the package's
 * actions: two small templates are imported, the team's form of each is published with `PublishForm`, and the
 * app users are made and given their forms by the access actions. An app user's token is used for requests
 * and never handed to an expectation.
 */

function accessActor(): Actor
{
    return TeamForms::actor();
}

/**
 * A team with a project and two forms the package published, on ODK Central and here.
 *
 * @return array{team: Team, project: Project, projectId: int, a: Form, b: Form, idA: string, idB: string, versionA: string, versionB: string}
 */
function teamWithTwoPublishedForms(): array
{
    TeamForms::prepare();
    $team = Team::factory()->create(['name' => 'Synthetic Team']);
    $forms = [];

    foreach (['a' => 'Synthetic form A', 'b' => 'Synthetic form B'] as $key => $title) {
        $form = TeamForms::formFor(TeamForms::smallTemplate($title), $team);
        $published = TeamForms::publish($form);

        if ($published->status !== OperationStatus::Succeeded) {
            throw new RuntimeException('The form was not published: '.TeamForms::outcome($published));
        }

        $forms[$key] = $form->refresh();
    }

    $project = Project::query()->where('owner_key', $team->getKey())->sole();

    return [
        'team' => $team,
        'project' => $project,
        'projectId' => (int) $project->central_project_id,
        ...$forms,
        'idA' => $forms['a']->central_form_id,
        'idB' => $forms['b']->central_form_id,
        'versionA' => (string) TeamForms::publishedBuildOf($forms['a'])?->central_version,
        'versionB' => (string) TeamForms::publishedBuildOf($forms['b'])?->central_version,
    ];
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
    $given = teamWithTwoPublishedForms();
    $projectId = $given['projectId'];

    $enumerator = app(CreateEnumeratorAppUser::class)->handle(accessActor(), $given['team'], 'Synthetic Enumerator', [$given['a']]);
    $asEnumerator = fn () => $this->central->asAppUser((string) $enumerator->token);

    expect(formsListedFor($this->central, $enumerator, $projectId))->toBe([$given['idA']])
        ->and($asEnumerator()->get("projects/{$projectId}/forms/{$given['idA']}.xml")->status())->toBe(200)
        ->and($asEnumerator()->get("projects/{$projectId}/forms/{$given['idB']}.xml")->status())->toBe(403)
        ->and($this->central->submitAsAppUser((string) $enumerator->token, $projectId, $given['idA'], $given['versionA'])->status())->toBe(201)
        // Recorded: on the OpenRosa submission route ODK Central refuses a form the app user was not given
        // with 401, where its REST routes answer 403.
        ->and($this->central->submitAsAppUser((string) $enumerator->token, $projectId, $given['idB'], $given['versionB'])->status())->toBe(401)
        ->and($this->central->submissionCount($projectId, $given['idA']))->toBe(1)
        ->and($this->central->submissionCount($projectId, $given['idB']))->toBe(0);
});

it('refuses an app user everything that is not filling in its forms', function () {
    $given = teamWithTwoPublishedForms();
    $projectId = $given['projectId'];
    $enumerator = app(CreateEnumeratorAppUser::class)->handle(accessActor(), $given['team'], 'Synthetic Enumerator', [$given['a']]);
    $asEnumerator = fn () => $this->central->asAppUser((string) $enumerator->token)->acceptJson();

    $statuses = [
        'list app users' => $asEnumerator()->get("projects/{$projectId}/app-users")->status(),
        'read submissions' => $asEnumerator()->get("projects/{$projectId}/forms/{$given['idA']}/submissions")->status(),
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
    $given = teamWithTwoPublishedForms();
    $projectId = $given['projectId'];

    $shared = app(EnsureAppUser::class)->handle(accessActor(), $given['team']);
    $enumerator = app(CreateEnumeratorAppUser::class)->handle(accessActor(), $given['team'], 'Synthetic Enumerator', [$given['a']]);
    $again = app(FormAccess::class)->sync($given['b']);

    expect(formsListedFor($this->central, $shared, $projectId))->toBe(collect([$given['idA'], $given['idB']])->sort()->values()->all())
        ->and(formsListedFor($this->central, $enumerator, $projectId))->toBe([$given['idA']])
        ->and($again->published)->toBeTrue()
        ->and($again->changed())->toBeFalse()
        ->and($again->unknown)->toBe([])
        // P1: the access is on each form. Neither app user holds a role on the project itself.
        ->and(array_intersect(array_column($this->central->projectAssignments($projectId), 'actorId'), [(int) $shared->central_id, (int) $enumerator->central_id]))->toBe([])
        // Both hold one and the same role on form A, the one ODK Central calls `app-user`. (Recorded: the form
        // also has an assignment ODK Central made itself when it was published, to an actor that is no app user.)
        ->and(array_unique(array_column(array_filter(
            $this->central->formAssignments($projectId, $given['idA']),
            fn (array $assignment): bool => in_array($assignment['actorId'], [(int) $shared->central_id, (int) $enumerator->central_id], true),
        ), 'roleId')))->toHaveCount(1)
        ->and(app(AssignmentsEndpoint::class)->appUsersOf($projectId, $given['idA']))->toEqualCanonicalizing([(int) $shared->central_id, (int) $enumerator->central_id])
        ->and(app(AssignmentsEndpoint::class)->appUsersOf($projectId, $given['idB']))->toBe([(int) $shared->central_id]);
});

it('follows a change of an enumerator\'s forms on ODK Central', function () {
    $given = teamWithTwoPublishedForms();
    $projectId = $given['projectId'];
    $enumerator = app(CreateEnumeratorAppUser::class)->handle(accessActor(), $given['team'], 'Synthetic Enumerator', [$given['a']]);

    app(SetAppUserForms::class)->handle(accessActor(), $enumerator, [$given['b']]);
    $afterChange = formsListedFor($this->central, $enumerator, $projectId);
    $sentByTheSameListAgain = $this->exchanges->during(fn () => app(SetAppUserForms::class)->handle(accessActor(), $enumerator, [$given['b']]));

    expect($afterChange)->toBe([$given['idB']])
        ->and($sentByTheSameListAgain)->toBe([]);
});

it('treats an assignment made twice, and one removed twice, as done', function () {
    $given = teamWithTwoPublishedForms();
    $projectId = $given['projectId'];
    $enumerator = app(CreateEnumeratorAppUser::class)->handle(accessActor(), $given['team'], 'Synthetic Enumerator');
    $actorId = (int) $enumerator->central_id;
    $assignments = app(AssignmentsEndpoint::class);

    $assignments->assign($projectId, $given['idA'], $actorId);
    $assignments->assign($projectId, $given['idA'], $actorId);
    $assigned = $assignments->appUsersOf($projectId, $given['idA']);
    $assignments->unassign($projectId, $given['idA'], $actorId);
    $assignments->unassign($projectId, $given['idA'], $actorId);

    expect($assigned)->toBe([$actorId])
        ->and($assignments->appUsersOf($projectId, $given['idA']))->toBe([]);
});

it('ends an app user\'s access at once when it is revoked', function () {
    $given = teamWithTwoPublishedForms();
    $projectId = $given['projectId'];
    $enumerator = app(CreateEnumeratorAppUser::class)->handle(accessActor(), $given['team'], 'Synthetic Enumerator', [$given['a']]);
    $token = (string) $enumerator->token;
    $before = $this->central->asAppUser($token)->get("projects/{$projectId}/formList")->status();

    $revoked = app(RevokeAppUser::class)->handle(accessActor(), $enumerator);
    $listAfter = $this->central->asAppUser($token)->get("projects/{$projectId}/formList")->status();
    $after = $this->central->asAppUser($token)->acceptJson()->get("projects/{$projectId}/forms/{$given['idA']}");
    $again = $this->exchanges->during(fn () => app(RevokeAppUser::class)->handle(accessActor(), $revoked));

    expect($before)->toBe(200)
        ->and($listAfter)->toBe(403)
        ->and([$after->status(), $after->json('code')])->toBe([403, 403.1])
        ->and($revoked->revoked_at)->not->toBeNull()
        ->and($this->central->appUsers($projectId))->toBe([])
        ->and($again)->toBe([]);
});

it('replaces the shared app user whose access was revoked on ODK Central by hand', function () {
    $given = teamWithTwoPublishedForms();
    $projectId = $given['projectId'];
    $shared = app(EnsureAppUser::class)->handle(accessActor(), $given['team']);
    // "Revoke access" in ODK Central ends the app user's session and keeps the app user.
    $this->central->dropSession((string) $shared->token);
    $listedAfterRevoking = $this->central->appUsers($projectId);

    $replacement = app(EnsureAppUser::class)->handle(accessActor(), $given['team']);

    expect($listedAfterRevoking)->toBe([['id' => (int) $shared->central_id, 'displayName' => $shared->display_name, 'hasToken' => false]])
        ->and($replacement->is($shared))->toBeFalse()
        ->and($shared->refresh()->revoked_at)->not->toBeNull()
        ->and(formsListedFor($this->central, $replacement, $projectId))->toBe(collect([$given['idA'], $given['idB']])->sort()->values()->all());
});
