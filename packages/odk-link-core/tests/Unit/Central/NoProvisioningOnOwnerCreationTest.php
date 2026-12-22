<?php

/*
 * C5 design, section 5.3 (L87): creating an owner never calls ODK Central. There is no model hook in the
 * package and none is asked of the host: a project appears the first time something needs it.
 */

use Illuminate\Support\Facades\Http;
use Stats4sd\OdkLink\Core\Central\ProjectProvisioner;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

it('makes no request to Central when an owner is created', function () {
    Http::fake();

    $team = Team::factory()->create();
    $team->update(['name' => 'Renamed Team']);
    $team->forceFill(['archived_at' => now()])->save();

    Http::assertNothingSent();
    expect(Project::query()->count())->toBe(0);
});

it('makes the project the first time something asks for it', function () {
    $central = (new FakeOdkCentral)->fake();
    $team = Team::factory()->create();

    expect($central->requests())->toBe([]);

    app(ProjectProvisioner::class)->ensure($team);

    expect($central->requests('POST', '/projects'))->toHaveCount(1)
        ->and(Project::query()->where('owner_id', $team->id)->sole()->central_project_id)->toBeInt();
});
