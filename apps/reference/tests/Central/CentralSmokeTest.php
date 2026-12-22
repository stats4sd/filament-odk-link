<?php

use Tests\Central\Support\CentralSandbox;

/**
 * Opt-in smoke step against a real ODK Central. Not part of the default run and not run in CI.
 * First run on ODK Central v2026.3.1 on 2026-12-22: see tests/Central/README.md.
 */
it('authenticates, creates a disposable project and deletes it again', function () {
    $project = $this->central->createDisposableProject();

    expect($this->central->isAuthenticated())->toBeTrue()
        ->and($project['name'])->toStartWith(CentralSandbox::ProjectPrefix)
        ->and($this->central->findProject($project['id']))->toMatchArray(['id' => $project['id'], 'name' => $project['name']]);

    $this->central->deleteCreatedProjects();

    expect($this->central->findProject($project['id']))->toBeNull();
});
