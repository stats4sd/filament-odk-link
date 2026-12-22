<?php

use App\Models\Team;
use Stats4sd\OdkLink\Core\Actions\ReadDraftCredential;
use Tests\Central\Support\TeamForms;

/*
 * Runbook step 4: the draft a deploy made can be tried. The address `ReadDraftCredential` gives a device is
 * used as it is, so the draft token the package stored is proved to be the one ODK Central accepts. The
 * credential is never handed to an expectation.
 */

it('accepts two test submissions on the deployed draft, at the address the package gives for it', function () {
    TeamForms::prepare();
    $form = TeamForms::formFor(TeamForms::householdTemplate(), Team::factory()->create(['name' => 'Synthetic Team']));
    TeamForms::deploy($form);
    $projectId = TeamForms::projectIdOf($form);
    $version = TeamForms::draftBuildOf($form)->central_version;

    $credential = app(ReadDraftCredential::class)->handle(TeamForms::actor(), $form->refresh());
    $statuses = [
        $this->central->submitToDraft($credential, $form->central_form_id, $version)->status(),
        $this->central->submitToDraft($credential, $form->central_form_id, $version)->status(),
    ];

    expect($statuses)->toBe([201, 201])
        ->and($this->central->draftSubmissionCount($projectId, $form->central_form_id))->toBe(2)
        // A test submission publishes nothing.
        ->and($this->central->versionsOf($projectId, $form->central_form_id))->toBe([]);
});
