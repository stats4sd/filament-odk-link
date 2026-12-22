<?php

use App\Models\Team;
use Stats4sd\OdkLink\Core\Actions\EnsureAppUser;
use Stats4sd\OdkLink\Core\Actions\ReadDraftCredential;
use Stats4sd\OdkLink\Core\Actions\ReadFormState;
use Stats4sd\OdkLink\Core\Central\AssignmentsEndpoint;
use Stats4sd\OdkLink\Core\Enums\BuildStep;
use Stats4sd\OdkLink\Core\Forms\FormStatus;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Tests\Central\Support\TeamForms;

/*
 * Runbook step 5 (F7, F10): `PublishForm` makes the build the one live version, gives the owner's app users
 * the form, and leaves a draft of the same version behind to keep testing on.
 */

beforeEach(function () {
    TeamForms::prepare();
    $this->team = Team::factory()->create(['name' => 'Synthetic Team']);
    $this->form = TeamForms::formFor(TeamForms::householdTemplate(), $this->team);
});

it('publishes the deployed draft as one live version and restores a draft of it with its files', function () {
    TeamForms::deploy($this->form);
    $projectId = TeamForms::projectIdOf($this->form);
    $xmlFormId = $this->form->central_form_id;
    $draftBefore = $this->central->draftOf($projectId, $xmlFormId);

    $operation = null;
    $sent = $this->exchanges->during(function () use (&$operation): void {
        $operation = TeamForms::publish($this->form);
    });

    $build = FormBuild::query()->sole();
    $draftAfter = $this->central->draftOf($projectId, $xmlFormId);
    $state = app(ReadFormState::class)->handle(TeamForms::actor(), $this->form->refresh());
    // The token the build holds now is the restored draft's: a test submission at the package's address is taken.
    $credential = app(ReadDraftCredential::class)->handle(TeamForms::actor(), $this->form);

    expect($operation->status)->toBe(OperationStatus::Succeeded, TeamForms::outcome($operation))
        ->and($this->central->versionsOf($projectId, $xmlFormId))->toBe([$build->central_version])
        ->and($this->form->published_build_id)->toBe($build->id)
        ->and($this->form->draft_build_id)->toBe($build->id)
        ->and($build->step)->toBe(BuildStep::DraftRestored)
        ->and($state->status())->toBe(FormStatus::Published)
        // The draft was this build's already: no workbook and no file is sent again, only the publication and the new draft.
        ->and(TeamForms::writes($sent))->toBe([
            "POST /projects/{$projectId}/forms/{$xmlFormId}/draft/publish",
            "POST /projects/{$projectId}/forms/{$xmlFormId}/draft",
        ])
        ->and($draftAfter['version'])->toBe($build->central_version)
        ->and($draftAfter['attachments'])->toBe($draftBefore['attachments'])
        ->and($draftAfter['tokenDigest'])->not->toBe($draftBefore['tokenDigest'])
        ->and($this->central->submitToDraft($credential, $xmlFormId, $build->central_version)->status())->toBe(201);
});

it('publishes a form that was never deployed in one run, and gives it to the owner\'s shared app user', function () {
    $shared = app(EnsureAppUser::class)->handle(TeamForms::actor(), $this->team);

    $operation = TeamForms::publish($this->form);

    $build = FormBuild::query()->sole();
    $projectId = TeamForms::projectIdOf($this->form);
    $xmlFormId = $this->form->central_form_id;
    $listed = $this->central->asAppUser((string) $shared->token)->get("projects/{$projectId}/formList");

    expect($operation->status)->toBe(OperationStatus::Succeeded, TeamForms::outcome($operation))
        ->and($this->central->versionsOf($projectId, $xmlFormId))->toBe([$build->central_version])
        ->and($this->central->draftOf($projectId, $xmlFormId)['version'])->toBe($build->central_version)
        ->and($this->form->refresh()->published_build_id)->toBe($build->id)
        ->and(app(AssignmentsEndpoint::class)->appUsersOf($projectId, $xmlFormId))->toBe([(int) $shared->central_id])
        ->and($listed->status())->toBe(200)
        ->and(str_contains($listed->body(), "<formID>{$xmlFormId}</formID>"))->toBeTrue()
        ->and(str_contains($listed->body(), "<version>{$build->central_version}</version>"))->toBeTrue();
});
