<?php

use App\Models\Team;
use Stats4sd\OdkLink\Core\Actions\SetDataMapping;
use Stats4sd\OdkLink\Core\Models\DataTable;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Tests\Central\Support\TeamForms;

/*
 * Runbook step 6 (F7, M1, L58): publishing what is already live makes no version on ODK Central; a changed
 * form makes exactly one more, and so does a change of the data mapping alone.
 */

beforeEach(function () {
    TeamForms::prepare();
    $this->form = TeamForms::formFor(TeamForms::householdTemplate(), Team::factory()->create(['name' => 'Synthetic Team']));
    $first = TeamForms::publish($this->form);
    expect($first->status)->toBe(OperationStatus::Succeeded, TeamForms::outcome($first));
    $this->projectId = TeamForms::projectIdOf($this->form);
    $this->first = TeamForms::publishedBuildOf($this->form);
});

it('makes no version and sends nothing when an unchanged form is published again', function () {
    $draft = $this->central->draftOf($this->projectId, $this->form->central_form_id);

    $again = null;
    $sent = $this->exchanges->during(function () use (&$again): void {
        $again = TeamForms::publish($this->form);
    });

    expect($again->status)->toBe(OperationStatus::Succeeded, TeamForms::outcome($again))
        ->and(TeamForms::writes($sent))->toBe([])
        ->and($again->counts['unchanged'] ?? null)->toBe(1)
        ->and(FormBuild::query()->count())->toBe(1)
        ->and($this->central->versionsOf($this->projectId, $this->form->central_form_id))->toBe([$this->first->central_version])
        ->and($this->central->draftOf($this->projectId, $this->form->central_form_id))->toBe($draft);
});

it('makes a second version when a changed form is deployed and published', function () {
    TeamForms::hideADistrict($this->form);

    $deploy = TeamForms::deploy($this->form);
    $liveAfterDeploy = $this->central->versionsOf($this->projectId, $this->form->central_form_id);
    $publish = TeamForms::publish($this->form);

    $second = TeamForms::publishedBuildOf($this->form);

    expect($deploy->status)->toBe(OperationStatus::Succeeded, TeamForms::outcome($deploy))
        ->and($publish->status)->toBe(OperationStatus::Succeeded, TeamForms::outcome($publish))
        // A deploy publishes nothing.
        ->and($liveAfterDeploy)->toBe([$this->first->central_version])
        ->and($second->id)->not->toBe($this->first->id)
        ->and($second->input_hash)->not->toBe($this->first->input_hash)
        ->and($this->central->versionsOf($this->projectId, $this->form->central_form_id))->toBe([$this->first->central_version, $second->central_version])
        ->and($this->central->draftOf($this->projectId, $this->form->central_form_id)['version'])->toBe($second->central_version);
});

it('makes exactly one more version when only the data mapping changed', function () {
    app(SetDataMapping::class)->handle(TeamForms::actor(), Template::query()->findOrFail($this->form->template_id), '/asset_rep', DataTable::factory()->create());

    $publish = TeamForms::publish($this->form);
    $second = TeamForms::publishedBuildOf($this->form);
    $versions = $this->central->versionsOf($this->projectId, $this->form->central_form_id);
    $again = TeamForms::publish($this->form);

    expect($publish->status)->toBe(OperationStatus::Succeeded, TeamForms::outcome($publish))
        ->and($second->id)->not->toBe($this->first->id)
        // The workbook is the same but for its version: only the mapping differs.
        ->and($second->input_hash)->toBe($this->first->input_hash)
        ->and($second->mapping_hash)->not->toBe($this->first->mapping_hash)
        ->and($versions)->toBe([$this->first->central_version, $second->central_version])
        ->and($again->status)->toBe(OperationStatus::Succeeded, TeamForms::outcome($again))
        ->and($this->central->versionsOf($this->projectId, $this->form->central_form_id))->toBe($versions);
});
