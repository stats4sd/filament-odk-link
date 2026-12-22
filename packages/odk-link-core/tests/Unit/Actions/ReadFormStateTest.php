<?php

/* C6 design, section 5: the guarded entry to a form's state. */

use Stats4sd\OdkLink\Core\Actions\ReadFormState;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Forms\FormState;
use Stats4sd\OdkLink\Core\Forms\FormStatus;
use Stats4sd\OdkLink\Core\Models\Form;

it('is guarded like every action', function () {
    $form = Form::factory()->withDraft()->create();

    expectGuarded(fn (Actor $by) => app(ReadFormState::class)->handle($by, $form), Ability::FormsManage, $form, Access::View);
});

it('returns the state of that form', function () {
    $form = Form::factory()->withDraft()->create();
    Form::factory()->create();

    $state = app(ReadFormState::class)->handle(asSystem(), $form);

    expect($state)->toBeInstanceOf(FormState::class)
        ->and($state->formId)->toBe($form->id)
        ->and($state->status())->toBe(FormStatus::DraftReady);
});
