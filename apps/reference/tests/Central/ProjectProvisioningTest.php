<?php

use App\Models\Team;
use Stats4sd\OdkLink\Core\Actions\EnsureProject;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\ProjectIdentity;
use Stats4sd\OdkLink\Core\Exceptions\ProvisioningRefused;
use Stats4sd\OdkLink\Core\Models\Project;
use Tests\Central\Support\CentralSandbox;

/*
 * Runbook step 2 (P22, L87): an owner's project on ODK Central is made on demand, once, and found again.
 * A stopped or slow ODK Central is not shown here: it needs a proxy in front of the server.
 */

function centralActor(): Actor
{
    return Actor::system('central suite');
}

it('makes one project for an owner however often it is asked for, named and marked as the platform\'s', function () {
    $team = Team::factory()->create(['name' => 'Synthetic Team']);

    $first = app(EnsureProject::class)->handle(centralActor(), $team);
    $second = app(EnsureProject::class)->handle(centralActor(), $team);
    $onCentral = $this->central->findProject((int) $first->central_project_id);

    expect($second->is($first))->toBeTrue()
        ->and($second->central_project_id)->toBe($first->central_project_id)
        ->and(Project::query()->count())->toBe(1)
        ->and($this->exchanges->matching('POST /projects'))->toHaveCount(1)
        ->and($onCentral['name'])->toBe(CentralSandbox::ProjectPrefix.' - Synthetic Team')
        ->and($onCentral['archived'] ?? false)->not->toBeTrue()
        // ODK Central kept the description it was sent with the new project: the marker is its last line.
        ->and(last(explode("\n", (string) $onCentral['description'])))->toBe(app(ProjectIdentity::class)->marker((int) $team->getKey()));
});

it('adopts the project ODK Central already has, by its marker, when the id was never recorded', function () {
    $team = Team::factory()->create(['name' => 'Synthetic Team']);
    $created = app(EnsureProject::class)->handle(centralActor(), $team);
    $centralId = (int) $created->central_project_id;
    $this->central->track($centralId);
    // What a process that stopped between ODK Central's answer and its own write leaves behind.
    Project::query()->whereKey($created->getKey())->update(['central_project_id' => null]);

    $adopted = app(EnsureProject::class)->handle(centralActor(), $team);

    expect((int) $adopted->central_project_id)->toBe($centralId)
        ->and($adopted->is($created))->toBeTrue()
        ->and($this->exchanges->matching('POST /projects'))->toHaveCount(1);
});

it('refuses, and recreates nothing, when the recorded project was deleted on ODK Central', function () {
    $team = Team::factory()->create(['name' => 'Synthetic Team']);
    $project = app(EnsureProject::class)->handle(centralActor(), $team);
    $this->central->track((int) $project->central_project_id);
    $this->central->deleteCreatedProjects();

    $refusal = null;

    try {
        app(EnsureProject::class)->handle(centralActor(), $team);
    } catch (ProvisioningRefused $refused) {
        $refusal = $refused->reason();
    }

    expect($refusal)->toBe(ProvisioningRefused::ProjectMissingOnCentral)
        ->and($this->exchanges->matching('POST /projects'))->toHaveCount(1)
        ->and($project->refresh()->central_project_id)->not->toBeNull();
});

it('makes the platform\'s own project once, for the checks of templates', function () {
    $first = app(EnsureProject::class)->handle(centralActor());
    $second = app(EnsureProject::class)->handle(centralActor());

    expect($second->is($first))->toBeTrue()
        ->and($first->owner_id)->toBeNull()
        ->and($this->exchanges->matching('POST /projects'))->toHaveCount(1)
        ->and($this->central->findProject((int) $first->central_project_id)['name'])->toBe(CentralSandbox::ProjectPrefix.' - template checks');
});
