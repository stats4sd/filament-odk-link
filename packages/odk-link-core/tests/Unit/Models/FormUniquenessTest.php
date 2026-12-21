<?php

use Illuminate\Database\UniqueConstraintViolationException;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

/* D3 / L82: one form per owner per template. */

it('refuses a second form for the same template and owner', function () {
    $form = Form::factory()->create();

    expect(fn () => Form::factory()->create(['template_id' => $form->template_id, 'owner_id' => $form->owner_id]))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and(Form::query()->count())->toBe(1);
});

it('allows another owner to have a form of the same template', function () {
    $form = Form::factory()->create();

    $otherOwnersForm = Form::factory()->create(['template_id' => $form->template_id, 'owner_id' => Team::factory()->create()->getKey()]);

    expect($otherOwnersForm->exists)->toBeTrue()
        ->and(Form::query()->where('template_id', $form->template_id)->count())->toBe(2);
});

it('allows the same owner to have a form of another template', function () {
    $form = Form::factory()->create();

    $formOfOtherTemplate = Form::factory()->create(['template_id' => Template::factory()->create()->getKey(), 'owner_id' => $form->owner_id]);

    expect($formOfOtherTemplate->exists)->toBeTrue()
        ->and(Form::query()->where('owner_id', $form->owner_id)->count())->toBe(2);
});

it('refuses two forms of one owner with the same Central form id', function () {
    $form = Form::factory()->create();

    expect(fn () => Form::factory()->create(['owner_id' => $form->owner_id, 'central_form_id' => $form->central_form_id]))
        ->toThrow(UniqueConstraintViolationException::class);
});
