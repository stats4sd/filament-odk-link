<?php

/*
 * C6 design, section 8 (L33): the drafts of one template, for an administrator after an import. Each form is
 * authorised by its own start, and a form the actor may not deploy is reported, never thrown, so one owner
 * cannot stop the others. Nothing is resolved or sent in the request.
 */

use Illuminate\Support\Facades\Queue;
use Stats4sd\OdkLink\Core\Actions\DeployDraft;
use Stats4sd\OdkLink\Core\Actions\DeployTemplateDrafts;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;

beforeEach(function () {
    $this->central = (new FakeOdkCentral)->fake();
    Queue::fake();
    $this->template = Template::factory()->create();
    $this->formFor = fn (?Team $team = null, array $states = []) => collect($states)
        ->reduce(fn ($factory, string $state) => $factory->{$state}(), Form::factory())
        ->create(['template_id' => $this->template->id, 'owner_id' => ($team ?? Team::factory()->create())->id]);
});

it('is guarded by templates.publish on the template', function () {
    expectGuarded(
        fn (Actor $by) => app(DeployTemplateDrafts::class)->handle($by, $this->template),
        Ability::TemplatesPublish,
        $this->template,
        Access::Change,
    );
});

it('tells a user who may not publish the template nothing about its forms, even one who may deploy a form', function () {
    $grants = GrantTable::install();
    $user = User::create(['name' => 'Manager of one team']);
    $team = Team::factory()->create();
    $grants->grant($user, Ability::FormsDeploy, [Access::View, Access::Change], $team);
    ($this->formFor)($team);
    ($this->formFor)();

    expect(fn () => app(DeployTemplateDrafts::class)->handle(Actor::user($user), $this->template))
        ->toThrow(AccessDenied::class)
        ->and(Operation::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('starts the forms the actor may deploy and reports the others, an inactive owner\'s included', function () {
    $grants = GrantTable::install();
    $user = User::create(['name' => 'Granted for two teams']);
    [$allowed, $inactive, $other] = [Team::factory()->create(), Team::factory()->create(), Team::factory()->create()];
    $grants->grant($user, Ability::FormsDeploy, [Access::View, Access::Change], $allowed);
    $grants->grant($user, Ability::TemplatesPublish, [Access::View, Access::Change]);
    $grants->grant($user, Ability::FormsDeploy, [Access::View, Access::Change], $inactive);
    $allowedForm = ($this->formFor)($allowed);
    $inactiveForm = ($this->formFor)($inactive);
    $otherForm = ($this->formFor)($other);
    $inactive->forceFill(['archived_at' => now()])->save();

    $result = app(DeployTemplateDrafts::class)->handle(Actor::user($user), $this->template);

    expect(formsStarted($result->started))->toBe([$allowedForm->id])
        ->and($result->denied)->toBe([$inactiveForm->id, $otherForm->id])
        ->and($result->started[0]->requested_by)->toBe($user->id)
        ->and($result->started[0]->context['batch'])->toBe($result->batch);
});

it('starts only the marked and the never-deployed forms of the template, one operation each', function () {
    $neverDeployed = ($this->formFor)();
    $marked = ($this->formFor)(states: ['withDraft', 'stale']);
    $current = ($this->formFor)(states: ['withDraft']);
    $anotherTemplates = Form::factory()->stale()->create();

    $result = app(DeployTemplateDrafts::class)->handle(asSystem(), $this->template);
    $everyForm = app(DeployTemplateDrafts::class)->handle(asSystem(), $this->template, onlyChanged: false);

    expect(formsStarted($result->started))->toBe([$neverDeployed->id, $marked->id])
        ->and(formsStarted($everyForm->started))->toBe([$current->id])
        ->and($everyForm->busy)->toBe([$neverDeployed->id, $marked->id])
        ->and($everyForm->batch)->not->toBe($result->batch)
        ->and(Operation::query()->where('subject_id', $anotherTemplates->id)->count())->toBe(0)
        ->and($this->central->requests())->toBe([]);
});

it('reports a busy form and a closed form, and starts the rest', function () {
    $busy = ($this->formFor)();
    $closed = ($this->formFor)(states: ['closed']);
    $free = ($this->formFor)();
    app(DeployDraft::class)->handle(asSystem(), $busy);

    $result = app(DeployTemplateDrafts::class)->handle(asSystem(), $this->template);

    expect([$result->busy, $result->closed, formsStarted($result->started)])->toBe([[$busy->id], [$closed->id], [$free->id]]);
});

it('starts nothing when ODK Central is not configured', function () {
    ($this->formFor)();
    config()->set('odk-link.odk.url', null);

    expect(fn () => app(DeployTemplateDrafts::class)->handle(asSystem(), $this->template))
        ->toThrow(fn (MissingPrecondition $missing) => expect($missing->preconditionCode())->toBe('central.url'))
        ->and(Operation::query()->count())->toBe(0);
});
