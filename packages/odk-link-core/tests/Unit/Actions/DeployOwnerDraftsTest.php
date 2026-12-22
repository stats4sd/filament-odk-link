<?php

/*
 * C6 design, section 8 (L33): the drafts of one owner. Each form is started through `DeployDraft`'s own
 * start, so it has its own operation, lock and outcome; the call only chooses the forms and reports those it
 * could not start. Nothing is resolved or sent in the request.
 */

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Actions\DeployDraft;
use Stats4sd\OdkLink\Core\Actions\DeployOwnerDrafts;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Jobs\DeployDraftJob;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

beforeEach(function () {
    $this->central = (new FakeOdkCentral)->fake();
    Queue::fake();
    $this->team = Team::factory()->create();
});

it('is guarded as a change to the deployed forms of the owner', function () {
    $form = Form::factory()->create(['owner_id' => $this->team->id]);

    expectGuarded(fn (Actor $by) => app(DeployOwnerDrafts::class)->handle($by, $this->team->fresh()), Ability::FormsDeploy, $form, Access::Change);
});

it('starts only the marked and the never-deployed forms of the owner, one operation each under one batch', function () {
    $neverDeployed = Form::factory()->create(['owner_id' => $this->team->id]);
    $marked = Form::factory()->withDraft()->stale()->create(['owner_id' => $this->team->id]);
    $current = Form::factory()->withDraft()->create(['owner_id' => $this->team->id]);
    $anotherOwners = Form::factory()->stale()->create();
    $builds = FormBuild::query()->count();

    $result = app(DeployOwnerDrafts::class)->handle(asSystem(), $this->team);

    expect(formsStarted($result->started))->toBe([$neverDeployed->id, $marked->id])
        ->and([$result->busy, $result->denied, $result->closed])->toBe([[], [], []])
        ->and(Str::isUuid($result->batch))->toBeTrue()
        ->and(Operation::query()->where('type', OperationType::Deploy->value)->pluck('context')->map(fn (array $context) => $context['batch'])->unique()->all())->toBe([$result->batch])
        ->and(Operation::query()->whereIn('subject_id', [$current->id, $anotherOwners->id])->count())->toBe(0)
        ->and($this->central->requests())->toBe([])
        ->and(FormBuild::query()->count())->toBe($builds);

    Queue::assertPushed(DeployDraftJob::class, 2);
});

it('also starts the forms whose draft is current when asked for every form', function () {
    $current = Form::factory()->withDraft()->create(['owner_id' => $this->team->id]);
    $marked = Form::factory()->withDraft()->stale()->create(['owner_id' => $this->team->id]);

    $result = app(DeployOwnerDrafts::class)->handle(asSystem(), $this->team, onlyChanged: false);

    expect(formsStarted($result->started))->toBe([$current->id, $marked->id]);
});

it('reports a form that is already being deployed and starts the rest', function () {
    $busy = Form::factory()->create(['owner_id' => $this->team->id]);
    $free = Form::factory()->create(['owner_id' => $this->team->id]);
    $running = app(DeployDraft::class)->handle(asSystem(), $busy);

    $result = app(DeployOwnerDrafts::class)->handle(asSystem(), $this->team);

    expect($result->busy)->toBe([$busy->id])
        ->and(formsStarted($result->started))->toBe([$free->id])
        ->and(Operation::query()->where('subject_id', $busy->id)->pluck('id')->all())->toBe([$running->id]);
});

it('reports a closed form and never starts it', function () {
    $closed = Form::factory()->closed()->stale()->create(['owner_id' => $this->team->id]);
    $open = Form::factory()->create(['owner_id' => $this->team->id]);

    $result = app(DeployOwnerDrafts::class)->handle(asSystem(), $this->team);

    expect($result->closed)->toBe([$closed->id])
        ->and(formsStarted($result->started))->toBe([$open->id])
        ->and(Operation::query()->where('subject_id', $closed->id)->count())->toBe(0);
});

it('starts nothing when ODK Central is not configured', function () {
    Form::factory()->create(['owner_id' => $this->team->id]);
    config()->set('odk-link.odk.url', null);

    expect(fn () => app(DeployOwnerDrafts::class)->handle(asSystem(), $this->team))
        ->toThrow(fn (MissingPrecondition $missing) => expect($missing->preconditionCode())->toBe('central.url'))
        ->and(Operation::query()->count())->toBe(0);
});
