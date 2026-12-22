<?php

use App\Models\Team;
use Stats4sd\OdkLink\Core\Actions\ReadFormState;
use Stats4sd\OdkLink\Core\Central\FormsEndpoint;
use Stats4sd\OdkLink\Core\Forms\FormStatus;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Tests\Central\Support\CentralSandbox;
use Tests\Central\Support\TeamForms;

/*
 * Runbook step 3 (F9): a team's form is sent to ODK Central as a draft from a fresh install, through the
 * package's actions only. The template is imported (ODK Central checks its workbook), the form made, and
 * `DeployDraft` does the rest: the team's project, the draft, its files, the schema and the draft token.
 */

beforeEach(function () {
    TeamForms::prepare();
    $this->team = Team::factory()->create(['name' => 'Synthetic Team']);
    $this->form = TeamForms::formFor(TeamForms::householdTemplate(), $this->team);
});

it('deploys a draft of a team\'s form from a fresh install, with its files, its schema and a token to test it', function () {
    $hadProject = Project::query()->where('owner_key', $this->team->id)->exists();

    $operation = TeamForms::deploy($this->form);

    $build = FormBuild::query()->sole();
    $projectId = TeamForms::projectIdOf($this->form);
    $xmlFormId = $this->form->central_form_id;
    $draft = $this->central->draftOf($projectId, $xmlFormId);
    $sent = collect($build->manifest['attachments'])->pluck('md5', 'name')->sortKeys()->all();
    $state = app(ReadFormState::class)->handle(TeamForms::actor(), $this->form->refresh());

    expect($operation->status)->toBe(OperationStatus::Succeeded, TeamForms::outcome($operation))
        // The project is made on demand, by the deploy.
        ->and($hadProject)->toBeFalse()
        ->and((string) $this->central->findProject($projectId)['name'])->toStartWith(CentralSandbox::ProjectPrefix)
        ->and($draft['version'])->toBe($build->central_version)
        // Every file the draft expects is there, with the bytes of the build.
        ->and(array_keys($sent))->toBe(['farms.csv', 'logo.png', 'villages.csv'])
        ->and($draft['attachments'])->toBe($sent)
        ->and($this->central->versionsOf($projectId, $xmlFormId))->toBe([])
        ->and($build->schema)->toEqual(app(FormsEndpoint::class)->draftFields($projectId, $xmlFormId))
        ->and($build->schema)->not->toBe([])
        ->and($this->form->draft_build_id)->toBe($build->id)
        ->and($this->form->published_build_id)->toBeNull()
        ->and($state->status())->toBe(FormStatus::DraftReady)
        ->and($state->canTestDraft())->toBeTrue();
});

it('sends nothing to ODK Central when an unchanged form is deployed again', function () {
    TeamForms::deploy($this->form);
    $projectId = TeamForms::projectIdOf($this->form);
    $before = $this->central->draftOf($projectId, $this->form->central_form_id);

    $again = null;
    $sent = $this->exchanges->during(function () use (&$again): void {
        $again = TeamForms::deploy($this->form);
    });

    expect($again->status)->toBe(OperationStatus::Succeeded, TeamForms::outcome($again))
        ->and(TeamForms::writes($sent))->toBe([])
        ->and($sent)->not->toBe([])
        ->and(FormBuild::query()->count())->toBe(1)
        ->and($again->counts['reused'] ?? null)->toBe(1)
        // The same draft, with the same token: nothing was replaced.
        ->and($this->central->draftOf($projectId, $this->form->central_form_id))->toBe($before);
});

it('replaces the draft and uploads only the file whose bytes changed', function () {
    TeamForms::deploy($this->form);
    $projectId = TeamForms::projectIdOf($this->form);
    $xmlFormId = $this->form->central_form_id;
    $before = $this->central->draftOf($projectId, $xmlFormId);
    $first = TeamForms::draftBuildOf($this->form);

    // The team hides one district: the workbook changes, and so does the CSV made from that list.
    TeamForms::hideADistrict($this->form);

    $second = null;
    $sent = $this->exchanges->during(function () use (&$second): void {
        $second = TeamForms::deploy($this->form);
    });

    $after = $this->central->draftOf($projectId, $xmlFormId);
    $build = TeamForms::draftBuildOf($this->form);
    $draftRoute = "/projects/{$projectId}/forms/{$xmlFormId}/draft";

    expect($second->status)->toBe(OperationStatus::Succeeded, TeamForms::outcome($second))
        ->and($build->id)->not->toBe($first->id)
        ->and($after['version'])->toBe($build->central_version)
        // Recorded: a draft that replaces another keeps its draft token.
        ->and($after['tokenDigest'])->toBe($before['tokenDigest'])
        // No second form, a new draft, and one file: the logo and the farms are the ones ODK Central already had.
        ->and(array_values(array_unique(TeamForms::writes($sent))))->toBe(["POST {$draftRoute}", "POST {$draftRoute}/attachments/villages.csv"])
        ->and($after['attachments']['villages.csv'])->not->toBe($before['attachments']['villages.csv'])
        ->and($after['attachments']['logo.png'])->toBe($before['attachments']['logo.png'])
        ->and($after['attachments']['farms.csv'])->toBe($before['attachments']['farms.csv'])
        ->and($this->central->versionsOf($projectId, $xmlFormId))->toBe([]);
});
