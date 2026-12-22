<?php

/* Section 9.5: the stale mark is a hint that keeps the earliest unbuilt change. */

use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;

it('marks the forms named, and no other, with the time and the reason', function () {
    $this->travelTo('2026-03-01 09:00:00');
    [$first, $second, $untouched] = Form::factory()->count(3)->create();

    $marked = app(MarkFormsStale::class)->forForms([$first->id, $second->id], MarkFormsStale::MODULE_SETTINGS);

    expect($marked)->toBe(2)
        ->and($first->refresh()->stale_since->toDateTimeString())->toBe('2026-03-01 09:00:00')
        ->and($second->refresh()->stale_reason)->toBe('module_settings')
        ->and($untouched->refresh()->only(['stale_since', 'stale_reason']))->toBe(['stale_since' => null, 'stale_reason' => null])
        ->and(app(MarkFormsStale::class)->forForms([], MarkFormsStale::MODULE_SETTINGS))->toBe(0);
});

it('keeps the time and the reason of a form that is already marked', function () {
    $this->travelTo('2026-01-05 10:00:00');
    $form = Form::factory()->stale('module_settings')->create();

    $this->travelTo('2026-03-01 09:00:00');
    $marked = app(MarkFormsStale::class)->forForms([$form->id], MarkFormsStale::TEMPLATE_IMPORT);

    expect($marked)->toBe(0)
        ->and($form->refresh()->stale_since->toDateTimeString())->toBe('2026-01-05 10:00:00')
        ->and($form->stale_reason)->toBe('module_settings');
});

it('marks every form of one template except the ones named', function () {
    $template = Template::factory()->create();
    [$first, $second, $excepted] = Form::factory()->count(3)->create(['template_id' => $template->id]);
    $otherTemplateForm = Form::factory()->create();

    $marked = app(MarkFormsStale::class)->forTemplate($template, MarkFormsStale::TEMPLATE_IMPORT, [$excepted->id]);

    expect($marked)->toBe(2)
        ->and(Form::query()->whereNotNull('stale_since')->orderBy('id')->pluck('id')->all())->toBe([$first->id, $second->id])
        ->and($first->refresh()->stale_reason)->toBe('template_import')
        ->and($otherTemplateForm->refresh()->stale_since)->toBeNull()
        ->and(app(MarkFormsStale::class)->forTemplate($template, MarkFormsStale::TEMPLATE_IMPORT))->toBe(1);
});
