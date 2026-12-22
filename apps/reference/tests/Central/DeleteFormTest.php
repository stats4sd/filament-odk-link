<?php

use App\Models\Team;
use Stats4sd\OdkLink\Core\Actions\DeleteForm;
use Stats4sd\OdkLink\Core\Actions\EnsureAppUser;
use Stats4sd\OdkLink\Core\Actions\ReadDraftCredential;
use Stats4sd\OdkLink\Core\Central\FormsEndpoint;
use Stats4sd\OdkLink\Core\Exceptions\DeletionRefused;
use Stats4sd\OdkLink\Core\Models\Form;
use Tests\Central\Support\TeamForms;

/*
 * Runbook step 25 (P17): deleting a form that was sent to ODK Central. It is refused while ODK Central holds
 * a submission for it; otherwise the form is deleted here first and on ODK Central after that has committed.
 */

beforeEach(function () {
    TeamForms::prepare();
    $this->team = Team::factory()->create(['name' => 'Synthetic Team']);
    $this->form = TeamForms::formFor(TeamForms::householdTemplate(), $this->team);
});

it('refuses to delete a published form while ODK Central holds a submission for it, and removes nothing', function () {
    $shared = app(EnsureAppUser::class)->handle(TeamForms::actor(), $this->team);
    TeamForms::publish($this->form);
    $projectId = TeamForms::projectIdOf($this->form);
    $xmlFormId = $this->form->central_form_id;
    $submitted = $this->central->submitAsAppUser((string) $shared->token, $projectId, $xmlFormId, TeamForms::publishedBuildOf($this->form)->central_version)->status();

    $refusal = null;
    $sent = $this->exchanges->during(function () use (&$refusal): void {
        try {
            app(DeleteForm::class)->handle(TeamForms::actor(), $this->form->refresh());
        } catch (DeletionRefused $refused) {
            $refusal = $refused;
        }
    });

    expect($submitted)->toBe(201)
        ->and($refusal)->toBeInstanceOf(DeletionRefused::class)
        ->and(array_column($refusal->impact->toArray()['blockers'], 'code'))->toBe(['submissions_on_central'])
        ->and(TeamForms::writes($sent))->toBe([])
        ->and(Form::query()->whereKey($this->form->id)->exists())->toBeTrue()
        ->and(app(FormsEndpoint::class)->find($projectId, $xmlFormId))->not->toBeNull()
        ->and($this->central->submissionCount($projectId, $xmlFormId))->toBe(1);
});

it('deletes a published form with no submission here, and then on ODK Central', function () {
    TeamForms::publish($this->form);
    $projectId = TeamForms::projectIdOf($this->form);
    $xmlFormId = $this->form->central_form_id;

    $sent = $this->exchanges->during(fn () => app(DeleteForm::class)->handle(TeamForms::actor(), $this->form->refresh()));

    expect(Form::query()->whereKey($this->form->id)->exists())->toBeFalse()
        ->and($sent)->toBe(["GET /projects/{$projectId}/forms/{$xmlFormId}.svc/Submissions", "DELETE /projects/{$projectId}/forms/{$xmlFormId}"])
        ->and(app(FormsEndpoint::class)->find($projectId, $xmlFormId))->toBeNull();
});

it('deletes a form that has only a draft, with the test submissions sent to that draft', function () {
    TeamForms::deploy($this->form);
    $projectId = TeamForms::projectIdOf($this->form);
    $xmlFormId = $this->form->central_form_id;
    $credential = app(ReadDraftCredential::class)->handle(TeamForms::actor(), $this->form->refresh());
    $submitted = $this->central->submitToDraft($credential, $xmlFormId, TeamForms::draftBuildOf($this->form)->central_version)->status();

    app(DeleteForm::class)->handle(TeamForms::actor(), $this->form->refresh());

    expect($submitted)->toBe(201)
        ->and(Form::query()->whereKey($this->form->id)->exists())->toBeFalse()
        ->and(app(FormsEndpoint::class)->find($projectId, $xmlFormId))->toBeNull();
});
