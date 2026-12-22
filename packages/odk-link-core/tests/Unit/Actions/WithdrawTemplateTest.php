<?php

/* Section 9.3: a withdrawn template is given to no more owners. What exists keeps working. */

use Stats4sd\OdkLink\Core\Actions\CreateForm;
use Stats4sd\OdkLink\Core\Actions\DistributeTemplate;
use Stats4sd\OdkLink\Core\Actions\SyncFormWithTemplate;
use Stats4sd\OdkLink\Core\Actions\WithdrawTemplate;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\TemplateNotAvailable;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

it('is guarded as a change to the publishing of the template', function () {
    $template = templateWithModules(attributes: ['owner_id' => Team::factory()->create()->id]);

    expectGuarded(
        fn (Actor $by) => app(WithdrawTemplate::class)->handle($by, $template),
        Ability::TemplatesPublish,
        $template,
        Access::Change,
    );
});

it('records when the template was withdrawn, once', function () {
    $template = templateWithModules();

    $this->travelTo('2026-03-01 09:00:00');
    $withdrawn = app(WithdrawTemplate::class)->handle(Actor::system('package test'), $template);
    $this->travelTo('2026-04-01 09:00:00');
    $again = app(WithdrawTemplate::class)->handle(Actor::system('package test'), $template->fresh());

    expect($withdrawn->withdrawn_at->toDateTimeString())->toBe('2026-03-01 09:00:00')
        ->and($again->withdrawn_at->toDateTimeString())->toBe('2026-03-01 09:00:00')
        ->and($template->fresh()->updated_at->toDateTimeString())->toBe('2026-03-01 09:00:00');
});

it('stops new forms and leaves the forms that exist working', function () {
    prepareImports();
    $template = importedTemplate();
    $form = app(CreateForm::class)->handle(Actor::system('package test'), $template, Team::factory()->create());

    app(WithdrawTemplate::class)->handle(Actor::system('package test'), $template);

    expect(fn () => app(CreateForm::class)->handle(Actor::system('package test'), $template, Team::factory()->create()))
        ->toThrow(fn (TemplateNotAvailable $refusal) => expect($refusal->reason())->toBe('withdrawn'))
        ->and(fn () => app(DistributeTemplate::class)->handle(Actor::system('package test'), $template))
        ->toThrow(fn (TemplateNotAvailable $refusal) => expect($refusal->reason())->toBe('withdrawn'))
        ->and(Form::query()->count())->toBe(1);

    // It can still be imported, and its form is still brought in line and marked.
    $operation = importWorkbook($template, workbookPath('template-v2.xlsx'));

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($template->refresh()->withdrawn_at)->not->toBeNull()
        ->and(selectionsOf($form))->toBe(['household', 'assets', 'crops', 'livelihoods', 'closing'])
        ->and($form->refresh()->stale_reason)->toBe('template_import')
        ->and(app(SyncFormWithTemplate::class)->handle(Actor::system('package test'), $form)->synced)->toBe([$form->id]);
});
