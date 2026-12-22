<?php

/*
 * For the tests of app users and form access (C5 design, section 6). They arrange the two sides the code
 * keeps in step: the rows of this installation and the state of a `FakeOdkCentral`.
 */

use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\ProjectProvisioner;
use Stats4sd\OdkLink\Core\Enums\AppUserScope;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\AppUserForm;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

function accessActor(): Actor
{
    return Actor::system('package test');
}

/** The owner's project, made on the fake the way the package makes it. */
function projectOnCentral(Team $team): Project
{
    return app(ProjectProvisioner::class)->ensure($team);
}

/** A form of the project's owner. Published: it has a published build here and a published form on the fake. */
function accessForm(FakeOdkCentral $central, Project $project, string $xmlFormId, bool $published = true): Form
{
    $factory = Form::factory()->state(['owner_id' => $project->owner_id, 'central_form_id' => $xmlFormId]);

    if (! $published) {
        return $factory->create();
    }

    $central->hasPublishedForm((int) $project->central_project_id, $xmlFormId);

    return $factory->published()->create()->refresh();
}

/**
 * An app user ODK Central has that no row records, as a call that stopped after its `POST` leaves it.
 *
 * @return array{id: int, token: string}
 */
function appUserLeftOnCentral(Project $project, string $displayName): array
{
    return centralApi()->post("/projects/{$project->central_project_id}/app-users", ['displayName' => $displayName])->json();
}

/** A finished app user: on the fake, and recorded here with its id and token. */
function finishedAppUser(Project $project, string $displayName = 'Synthetic Enumerator', AppUserScope $scope = AppUserScope::Enumerator): AppUser
{
    $remote = appUserLeftOnCentral($project, $displayName);

    $appUser = AppUser::factory()->create(['project_id' => $project->id, 'display_name' => $displayName, 'scope' => $scope]);
    $appUser->forceFill(['central_id' => $remote['id'], 'token' => $remote['token']])->save();

    return $appUser->refresh();
}

/** Records that the platform wants the app user to reach the form. Nothing is sent. */
function wantAccess(AppUser $appUser, Form $form): AppUserForm
{
    return AppUserForm::factory()->create(['app_user_id' => $appUser->id, 'form_id' => $form->id]);
}

/** @return list<int> The actors ODK Central has assigned to the form as app users, in order. */
function assignedOnCentral(Project $project, Form $form): array
{
    $actors = centralApi()->get("/projects/{$project->central_project_id}/forms/{$form->central_form_id}/assignments/app-user")->json();

    return collect($actors)->pluck('id')->sort()->values()->all();
}

function assignOnCentral(Project $project, Form $form, int $actorId): void
{
    centralApi()->post("/projects/{$project->central_project_id}/forms/{$form->central_form_id}/assignments/app-user/{$actorId}");
}

/** @return list<array<string, mixed>> The app users ODK Central lists for the project. */
function appUsersOnCentral(Project $project): array
{
    return centralApi()->get("/projects/{$project->central_project_id}/app-users")->json();
}

/** @return list<int> The forms the platform wants the app user to reach, in order. */
function formsWantedFor(AppUser $appUser): array
{
    return AppUserForm::query()->where('app_user_id', $appUser->id)->orderBy('form_id')->pluck('form_id')->all();
}

/**
 * Every request the fake received after the closure began, without the tests' own.
 *
 * @return list<string>
 */
function centralRequestsDuring(FakeOdkCentral $central, Closure $work): array
{
    $before = count($central->requests());

    $work();

    return array_slice($central->requests(), $before);
}
