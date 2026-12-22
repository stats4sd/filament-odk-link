<?php

/*
 * C6 design, section 9: the one job of a publish. The current draft is published under its build's version,
 * the form's app users are given access (L91), and a draft of the published version is made again. An
 * unchanged form never gets a second version (L58, F38, P18); a mapping-only change gets one (M1, L90). Every
 * case asserts the versions and the draft the fake holds.
 */

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Stats4sd\OdkLink\Core\Actions\SetDataMapping;
use Stats4sd\OdkLink\Core\Enums\AppUserScope;
use Stats4sd\OdkLink\Core\Enums\BuildStep;
use Stats4sd\OdkLink\Core\Events\FormDraftDeployed;
use Stats4sd\OdkLink\Core\Events\FormPublished;
use Stats4sd\OdkLink\Core\Forms\DraftState;
use Stats4sd\OdkLink\Core\Forms\FormState;
use Stats4sd\OdkLink\Core\Forms\FormStatus;
use Stats4sd\OdkLink\Core\Forms\LiveState;
use Stats4sd\OdkLink\Core\Models\DataTable;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Operations\LockKind;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Tests\Support\Central\WorkerKilled;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

beforeEach(function () {
    prepareImports();
    $this->central = (new FakeOdkCentral)->fake();
    [$this->form, $this->template, $this->team] = buildableForm();
    $this->published = [];
    Event::listen(FormPublished::class, function (FormPublished $event) {
        $this->published[] = $event;
    });
});

it('publishes the current draft without a new build', function () {
    expectSucceeded(deploy($this->form));
    $draft = draftBuildOf($this->form);

    $sent = centralRequestsDuring($this->central, function () use (&$operation) {
        $operation = expectSucceeded(publish($this->form));
    });

    $route = '/projects/' . centralProjectOf($this->form) . "/forms/{$this->form->central_form_id}";

    expect(FormBuild::query()->count())->toBe(1)
        ->and(centralWrites($sent))->toBe(["POST {$route}/draft/publish", "POST {$route}/draft"])
        ->and(versionsOnCentral($this->central, $this->form))->toBe([$draft->central_version])
        ->and($this->form->refresh()->published_build_id)->toBe($draft->id)
        ->and($this->form->draft_build_id)->toBe($draft->id)
        ->and($draft->refresh()->step)->toBe(BuildStep::DraftRestored)
        ->and($draft->published_at)->not->toBeNull()
        ->and($operation->counts)->toMatchArray(['reused' => 1, 'unchanged' => 0])
        ->and($operation->step)->toBe('recording');
});

it('restores the draft from the published version and keeps the snapshot time', function () {
    expectSucceeded(deploy($this->form));
    $draft = draftBuildOf($this->form);
    $firstToken = draftOnCentral($this->central, $this->form)['draftToken'];
    $times = [$draft->created_at->toIso8601String(), $draft->deployed_at->toIso8601String()];
    $this->travel(2)->hours();

    expectSucceeded(publish($this->form));

    $restored = draftOnCentral($this->central, $this->form);
    $state = FormState::of($this->form->refresh());

    expect($restored['version'])->toBe($draft->central_version)
        ->and(array_filter($restored['attachments']))->toHaveCount(3)
        ->and($restored['draftToken'])->not->toBe($firstToken)
        ->and(Crypt::decryptString($draft->refresh()->progress['draft_token']))->toBe($restored['draftToken'])
        ->and([$draft->created_at->toIso8601String(), $draft->deployed_at->toIso8601String()])->toBe($times)
        ->and([$state->draft, $state->live, $state->status()])->toBe([DraftState::Current, LiveState::Current, FormStatus::Published])
        ->and($state->unfinishedPublish)->toBeFalse()
        ->and($state->canTestDraft())->toBeTrue();
});

it('creates no version on a repeat publish', function () {
    expectSucceeded(publish($this->form));
    $version = versionsOnCentral($this->central, $this->form);
    $token = draftOnCentral($this->central, $this->form)['draftToken'];

    $sent = centralRequestsDuring($this->central, function () use (&$again) {
        $again = expectSucceeded(publish($this->form));
    });

    expect(centralWrites($sent))->toBe([])
        ->and(versionsOnCentral($this->central, $this->form))->toBe($version)->toHaveCount(1)
        ->and(draftOnCentral($this->central, $this->form)['draftToken'])->toBe($token)
        ->and(FormBuild::query()->count())->toBe(1)
        ->and($again->counts)->toMatchArray(['reused' => 1, 'unchanged' => 1])
        ->and($this->published)->toHaveCount(1);
});

it('deploys and publishes a form that was never deployed, and announces only the publication', function () {
    $deployed = [];
    Event::listen(FormDraftDeployed::class, function (FormDraftDeployed $event) use (&$deployed) {
        $deployed[] = $event;
    });

    $operation = expectSucceeded(publish($this->form));
    $build = publishedBuildOf($this->form);

    expect($deployed)->toBe([])
        ->and($this->published)->toHaveCount(1)
        ->and((array) $this->published[0])->toBe([
            'formId' => $this->form->id,
            'ownerId' => $this->team->id,
            'buildId' => $build->id,
            'centralVersion' => $build->central_version,
            'previousBuildId' => null,
            'operationId' => $operation->id,
            'requestedBy' => null,
            'draftRefreshed' => true,
        ])
        ->and(versionsOnCentral($this->central, $this->form))->toBe([$build->central_version])
        ->and($build->deployed_at)->not->toBeNull();
});

it('refreshes a changed draft first', function () {
    expectSucceeded(publish($this->form));
    $first = publishedBuildOf($this->form);
    supplyFile($this->template, 'logo.png', 'a newer synthetic logo');

    $steps = stepsDuring(function () {
        expectSucceeded(publish($this->form));
    });
    $second = publishedBuildOf($this->form);

    expect($second->id)->not->toBe($first->id)
        ->and($second->number)->toBe(2)
        ->and(versionsOnCentral($this->central, $this->form))->toBe([$first->central_version, $second->central_version])
        ->and(draftOnCentral($this->central, $this->form))->toMatchArray(['version' => $second->central_version])
        ->and(draftOnCentral($this->central, $this->form)['attachments']['logo.png'])->toBe(md5('a newer synthetic logo'))
        ->and($this->form->refresh()->draft_build_id)->toBe($second->id)
        ->and($this->published[1]->draftRefreshed)->toBeTrue()
        ->and($this->published[1]->previousBuildId)->toBe($first->id)
        ->and(staleMarkOf($this->form))->toBe(['since' => null, 'reason' => null])
        ->and(array_values(array_unique($steps)))->toBe(['preparing', 'building', 'storing_files', 'publishing', 'uploading', 'attachments', 'reading_schema', 'granting_access', 'restoring_draft', 'recording']);
});

it('publishes a new version after a mapping-only change', function () {
    expectSucceeded(publish($this->form));
    $first = publishedBuildOf($this->form);

    app(SetDataMapping::class)->handle(asSystem(), $this->template, '/asset_rep', DataTable::factory()->create());

    $marked = staleMarkOf($this->form)['reason'];
    expectSucceeded(publish($this->form));
    $second = publishedBuildOf($this->form);

    expect($marked)->toBe(MarkFormsStale::DATA_MAPPING)
        ->and($second->id)->not->toBe($first->id)
        ->and($second->input_hash)->toBe($first->input_hash)
        ->and($second->mapping_hash)->not->toBe($first->mapping_hash)
        ->and(versionsOnCentral($this->central, $this->form))->toBe([$first->central_version, $second->central_version])
        ->and($first->refresh()->mapping)->not->toBe($second->mapping)
        ->and($this->published)->toHaveCount(2);
});

it('grants access to the named app users only', function () {
    $project = projectOnCentral($this->team);
    $shared = finishedAppUser($project, 'Shared access', AppUserScope::Owner);
    $named = finishedAppUser($project, 'Named Enumerator');
    $notNamed = finishedAppUser($project, 'Another Enumerator');
    wantAccess($named, $this->form);

    expectSucceeded(publish($this->form));

    $build = publishedBuildOf($this->form);

    expect($this->central->assignedAppUsers((int) $project->central_project_id, $this->form->central_form_id))->toBe([$shared->central_id, $named->central_id])
        ->and($this->central->projectRolesOf((int) $project->central_project_id, $notNamed->central_id))->toBe([])
        ->and($this->central->projectRolesOf((int) $project->central_project_id, $named->central_id))->toBe([])
        ->and($build->progress['access'])->toMatchArray(['assigned' => [$shared->central_id, $named->central_id], 'unassigned' => [], 'unknown' => []]);
});

it('resumes access and the draft after a crash', function () {
    $project = projectOnCentral($this->team);
    $shared = finishedAppUser($project, 'Shared access', AppUserScope::Owner);
    $named = finishedAppUser($project, 'Named Enumerator');
    wantAccess($named, $this->form);
    $this->central->dieAfter('POST', "/projects/*/forms/*/assignments/app-user/{$shared->central_id}");

    $first = publish($this->form);
    $between = FormState::of($this->form->refresh());
    $draftBetween = draftOnCentral($this->central, $this->form);
    $eventsBetween = count($this->published);
    $second = publish($this->form);

    $build = publishedBuildOf($this->form);

    expect($first->status)->toBe(OperationStatus::Failed)
        ->and($first->errors[0]['exception_class'])->toBe(WorkerKilled::class)
        ->and($between->live)->toBe(LiveState::Current)
        ->and($between->unfinishedPublish)->toBeTrue()
        ->and($between->lastFailure?->operationId)->toBe($first->id)
        ->and($draftBetween)->toBeNull()
        ->and($eventsBetween)->toBe(0)
        ->and($second->status)->toBe(OperationStatus::Succeeded)
        ->and($this->central->assignedAppUsers((int) $project->central_project_id, $this->form->central_form_id))->toBe([$shared->central_id, $named->central_id])
        ->and(draftOnCentral($this->central, $this->form)['version'])->toBe($build->central_version)
        ->and(versionsOnCentral($this->central, $this->form))->toBe([$build->central_version])
        ->and($build->step)->toBe(BuildStep::DraftRestored)
        ->and($this->published)->toHaveCount(1)
        ->and($this->published[0]->operationId)->toBe($second->id)
        ->and(FormState::of($this->form->refresh())->unfinishedPublish)->toBeFalse();
});

it('records the version that went live when the worker was killed after publication, and publishes it once', function () {
    $this->central->dieAfter('POST', '/projects/*/forms/*/draft/publish');

    $first = publish($this->form);
    $pointerBetween = $this->form->refresh()->published_build_id;
    $second = publish($this->form);

    $build = FormBuild::query()->sole();

    expect($first->status)->toBe(OperationStatus::Failed)
        ->and($pointerBetween)->toBeNull()
        ->and($second->status)->toBe(OperationStatus::Succeeded)
        ->and($this->form->refresh()->published_build_id)->toBe($build->id)
        ->and(versionsOnCentral($this->central, $this->form))->toBe([$build->central_version])
        ->and($this->central->requests('POST', '/projects/*/forms/*/draft/publish'))->toHaveCount(1)
        ->and($this->published)->toHaveCount(1);
});

it('emits FormPublished once', function () {
    expectSucceeded(deploy($this->form));
    $first = expectSucceeded(publish($this->form));
    expectSucceeded(publish($this->form));
    expectSucceeded(deploy($this->form));
    expectSucceeded(publish($this->form));

    $build = publishedBuildOf($this->form);

    expect($this->published)->toHaveCount(1)
        ->and((array) $this->published[0])->toBe([
            'formId' => $this->form->id,
            'ownerId' => $this->team->id,
            'buildId' => $build->id,
            'centralVersion' => $build->central_version,
            'previousBuildId' => null,
            'operationId' => $first->id,
            'requestedBy' => null,
            'draftRefreshed' => false,
        ]);
});

it('releases the build lock when publication fails', function () {
    expectSucceeded(deploy($this->form));
    app(MarkFormsStale::class)->forForms([$this->form->id], MarkFormsStale::HOST_DATA);
    $mark = staleMarkOf($this->form);
    $this->central->failNext('POST', '/projects/*/forms/*/draft/publish', 403, 403.1, 'The authentication you provided does not have rights to perform that action.');

    $failed = publish($this->form);

    expect($failed->status)->toBe(OperationStatus::Failed)
        ->and($failed->failure_code)->toBe('central_forbidden')
        ->and(operations()->active($this->form, LockKind::FormBuild))->toBeNull()
        ->and(staleMarkOf($this->form))->toBe($mark)
        ->and($this->form->refresh()->published_build_id)->toBeNull()
        ->and(versionsOnCentral($this->central, $this->form))->toBe([])
        ->and($this->published)->toBe([])
        ->and(publish($this->form)->status)->toBe(OperationStatus::Succeeded)
        ->and(deploy($this->form)->status)->toBe(OperationStatus::Succeeded);
});

it('fails with version_conflict when ODK Central has had the version and something else is live', function () {
    expectSucceeded(deploy($this->form));
    $build = draftBuildOf($this->form);
    $route = '/projects/' . centralProjectOf($this->form) . "/forms/{$this->form->central_form_id}";
    centralApi()->post("{$route}/draft/publish?version={$build->central_version}");
    centralApi()->post("{$route}/draft");
    centralApi()->post("{$route}/draft/publish?version=published-by-hand");

    $operation = publish($this->form);

    expect($operation->status)->toBe(OperationStatus::Failed)
        ->and($operation->failure_code)->toBe('version_conflict')
        ->and($operation->errors[0]['central']['code'])->toBe('409.6')
        ->and($this->form->refresh()->published_build_id)->toBeNull()
        ->and(versionsOnCentral($this->central, $this->form))->toBe([$build->central_version, 'published-by-hand']);
});

it('makes the published build the draft again when a deployed change is undone and the form is published', function () {
    expectSucceeded(publish($this->form));
    $published = publishedBuildOf($this->form);
    setOwnerText($this->form->refresh(), baseRow($this->template, 'region'), 'fr', 'Zone');
    expectSucceeded(deploy($this->form));
    $changedDraft = draftBuildOf($this->form);
    setOwnerText($this->form->refresh(), baseRow($this->template, 'region'), 'fr', null);

    $operation = expectSucceeded(publish($this->form));
    $state = FormState::of($this->form->refresh());

    expect($changedDraft->id)->not->toBe($published->id)
        ->and($this->form->draft_build_id)->toBe($published->id)
        ->and($this->form->published_build_id)->toBe($published->id)
        ->and(draftOnCentral($this->central, $this->form)['version'])->toBe($published->central_version)
        ->and(versionsOnCentral($this->central, $this->form))->toBe([$published->central_version])
        ->and([$state->draft, $state->live])->toBe([DraftState::Current, LiveState::Current])
        ->and($operation->counts['unchanged'])->toBe(1)
        ->and($this->published)->toHaveCount(1);
});
