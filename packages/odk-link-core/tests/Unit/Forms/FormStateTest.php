<?php

/*
 * C6 design, section 5 (L32, L39, F7, F10, F22): where a form stands is derived on read from its row, the
 * two builds it points at and its operations. Nothing is stored that could disagree with them.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Stats4sd\OdkLink\Core\Enums\BuildStep;
use Stats4sd\OdkLink\Core\Forms\DraftState;
use Stats4sd\OdkLink\Core\Forms\FormState;
use Stats4sd\OdkLink\Core\Forms\FormStatus;
use Stats4sd\OdkLink\Core\Forms\LiveState;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Operations\OperationType;

/** A form whose draft and published build are one build, as a publish leaves it. */
function publishedForm(BuildStep $step = BuildStep::DraftRestored): Form
{
    $form = Form::factory()->create();
    $build = FormBuild::factory()->published()->create(['form_id' => $form->id, 'step' => $step]);
    $form->forceFill(['draft_build_id' => $build->id, 'published_build_id' => $build->id])->save();

    return $form->refresh();
}

/** Deploys a newer draft of a published form: the draft pointer moves, the published one stays. */
function withNewerDraft(Form $form): FormBuild
{
    $build = FormBuild::factory()->deployed()->create(['form_id' => $form->id, 'number' => 2]);
    $form->forceFill(['draft_build_id' => $build->id])->save();

    return $build;
}

/** @return array{0: DraftState, 1: LiveState, 2: FormStatus, 3: bool, 4: bool} Draft, live, status, needs deploy, needs publish. */
function standing(Form $form): array
{
    $state = FormState::of($form);

    return [$state->draft, $state->live, $state->status(), $state->needsDeploy(), $state->needsPublish()];
}

it('reads a form that was never deployed', function () {
    $form = Form::factory()->create();
    $state = FormState::of($form);

    expect(standing($form))->toBe([DraftState::None, LiveState::NotPublished, FormStatus::NeverDeployed, true, false])
        ->and([$state->formId, $state->closed, $state->current, $state->lastFailure, $state->staleSince, $state->draftBuildId, $state->draftNumber, $state->snapshotAt, $state->deployedAt, $state->publishedBuildId, $state->publishedVersion, $state->publishedAt, $state->unfinishedPublish, $state->canTestDraft()])
        ->toBe([$form->id, false, null, null, null, null, null, null, null, null, null, null, false, false]);
});

it('reads a never-deployed form as never deployed even when it is marked', function () {
    expect(standing(Form::factory()->stale('owner_text')->create()))->toBe([DraftState::None, LiveState::NotPublished, FormStatus::NeverDeployed, true, false]);
});

it('reads a current draft that is not published', function () {
    $form = Form::factory()->withDraft()->create();

    expect(standing($form))->toBe([DraftState::Current, LiveState::NotPublished, FormStatus::DraftReady, false, true]);
});

it('reads a draft as out of date once the form is marked', function () {
    $this->travelTo('2026-03-01 09:00:00');
    $form = Form::factory()->withDraft()->stale('module_settings')->create();
    $state = FormState::of($form);

    expect(standing($form))->toBe([DraftState::OutOfDate, LiveState::NotPublished, FormStatus::DraftOutOfDate, true, false])
        ->and($state->staleSince->toDateTimeString())->toBe('2026-03-01 09:00:00')
        ->and($state->staleReason)->toBe('module_settings');
});

it('reads a published form whose draft is what is live', function () {
    $this->travelTo('2026-03-01 09:00:00');
    $form = publishedForm();
    $state = FormState::of($form);
    $build = FormBuild::query()->findOrFail($form->published_build_id);

    expect(standing($form))->toBe([DraftState::Current, LiveState::Current, FormStatus::Published, false, false])
        ->and([$state->publishedBuildId, $state->publishedVersion, $state->draftBuildId, $state->draftNumber])->toBe([$build->id, $build->central_version, $build->id, $build->number])
        ->and($state->publishedAt->toDateTimeString())->toBe('2026-03-01 09:00:00');
});

it('says the live form differs from the draft by comparing the two builds', function () {
    $form = publishedForm();

    // A draft deploy moves one pointer: the form stops reading as published, and nothing was toggled.
    withNewerDraft($form);

    expect(standing($form))->toBe([DraftState::Current, LiveState::Behind, FormStatus::DraftReady, false, true]);

    // A publish moves the other pointer to the same build: it reads as published until the next change.
    $form->forceFill(['published_build_id' => $form->draft_build_id])->save();

    expect(standing($form))->toBe([DraftState::Current, LiveState::Current, FormStatus::Published, false, false]);
});

it('reads what is live as behind once the form changes after a publish', function () {
    $form = publishedForm();
    $form->forceFill(['stale_since' => now(), 'stale_reason' => 'owner_text'])->save();

    expect(standing($form))->toBe([DraftState::OutOfDate, LiveState::Behind, FormStatus::DraftOutOfDate, true, false]);
});

it('reads a closed form as closed, whatever else is true of it', function () {
    $form = publishedForm();
    $form->forceFill(['closed_at' => now()])->save();
    FormBuild::query()->whereKey($form->draft_build_id)->update(['progress' => json_encode(['draft_token' => 'sealed'])]);
    $state = FormState::of($form);

    expect($state->closed)->toBeTrue()
        ->and($state->status())->toBe(FormStatus::Closed)
        ->and([$state->draft, $state->live])->toBe([DraftState::Current, LiveState::Current])
        ->and($state->canTestDraft())->toBeFalse();
});

it('offers a test link only for a current draft that has a token', function () {
    $form = Form::factory()->withDraft()->create();

    expect(FormState::of($form)->canTestDraft())->toBeFalse();

    FormBuild::query()->whereKey($form->draft_build_id)->update(['progress' => json_encode(['draft_token' => 'sealed', 'attachments' => []])]);

    expect(FormState::of($form)->canTestDraft())->toBeTrue();

    $form->forceFill(['stale_since' => now(), 'stale_reason' => 'owner_text'])->save();

    expect(FormState::of($form)->canTestDraft())->toBeFalse();
});

it('shows the queued or running deploy or publish of the form', function (OperationType $type, string $status) {
    $form = Form::factory()->withDraft()->create();
    Operation::factory()->forSubject($form, OperationType::Deploy)->succeeded()->create();
    Operation::factory()->forSubject(Form::factory()->create(), OperationType::Deploy)->running()->create();
    $operation = Operation::factory()->forSubject($form, $type)->{$status}()->create(['step' => 'attachments']);

    $current = FormState::of($form)->current;

    expect($current?->id)->toBe($operation->id)
        ->and([$current->type, $current->status->value, $current->step])->toBe([$type, $status, 'attachments']);
})->with([
    'a queued deploy' => [OperationType::Deploy, 'queued'],
    'a running deploy' => [OperationType::Deploy, 'running'],
    'a running publish' => [OperationType::Publish, 'running'],
]);

it('shows the last failure, and no longer once a later run succeeded', function () {
    $this->travelTo('2026-03-01 09:00:00');
    $form = Form::factory()->withDraft()->create();
    Operation::factory()->forSubject($form, OperationType::Deploy)->succeeded()->create();
    $failed = Operation::factory()->forSubject($form, OperationType::Publish)->failed('form_invalid')->create([
        'errors' => [['code' => 'unexpected', 'params' => []], ['code' => 'form_invalid', 'params' => ['count' => 3]]],
    ]);
    // Another form's failure, and a failed run of another kind on this one, are not this form's last failure.
    Operation::factory()->forSubject(Form::factory()->create(), OperationType::Deploy)->failed('central_unavailable')->create();
    Operation::factory()->forSubject($form, OperationType::Pull)->failed('timed_out')->create();

    $failure = FormState::of($form)->lastFailure;

    expect([$failure->operationId, $failure->type, $failure->code, $failure->params])->toBe([$failed->id, OperationType::Publish, 'form_invalid', ['count' => 3]])
        ->and($failure->message())->toBe('The form has 3 problem(s) that must be fixed before it can be sent to ODK Central.')
        ->and($failure->at->toDateTimeString())->toBe('2026-03-01 09:00:00');

    // A run that is still going leaves the failure in view; a success removes it.
    $running = Operation::factory()->forSubject($form, OperationType::Deploy)->running()->create();

    expect(FormState::of($form)->lastFailure?->operationId)->toBe($failed->id);

    $running->forceFill(['status' => OperationStatus::Succeeded, 'finished_at' => now(), 'active_lock' => null])->save();

    expect(FormState::of($form)->lastFailure)->toBeNull()
        ->and(FormState::of($form)->current)->toBeNull();
});

it('keeps the snapshot time of the draft through a publish and a restored draft', function () {
    $this->travelTo('2026-03-01 09:00:00');
    $form = Form::factory()->create();
    $build = FormBuild::factory()->built()->create(['form_id' => $form->id]);

    $this->travelTo('2026-03-02 10:00:00');
    $build->forceFill(['step' => BuildStep::SchemaRead, 'deployed_at' => now()])->save();
    $form->forceFill(['draft_build_id' => $build->id])->save();

    $this->travelTo('2026-03-05 11:00:00');
    $build->forceFill(['step' => BuildStep::DraftRestored, 'published_at' => now()])->save();
    $form->forceFill(['published_build_id' => $build->id])->save();

    $state = FormState::of($form);

    expect($state->snapshotAt->toDateTimeString())->toBe('2026-03-01 09:00:00')
        ->and($state->deployedAt->toDateTimeString())->toBe('2026-03-02 10:00:00')
        ->and($state->publishedAt->toDateTimeString())->toBe('2026-03-05 11:00:00');
});

it('says a publish is unfinished until the draft is restored', function (BuildStep $step, bool $unfinished) {
    expect(FormState::of(publishedForm($step))->unfinishedPublish)->toBe($unfinished);
})->with([
    'published only' => [BuildStep::Published, true],
    'access granted' => [BuildStep::AccessGranted, true],
    'draft restored' => [BuildStep::DraftRestored, false],
]);

it('makes no request, writes nothing and runs the same queries for one form and for twenty', function () {
    $forms = collect(range(1, 20))->map(fn (int $index): Form => match ($index % 4) {
        0 => Form::factory()->create(),
        1 => Form::factory()->withDraft()->create(),
        2 => publishedForm(),
        default => tap(publishedForm(), fn (Form $form) => withNewerDraft($form)),
    });
    $forms->each(fn (Form $form) => Operation::factory()->forSubject($form, OperationType::Deploy)->failed('central_unavailable')->create());
    Operation::factory()->forSubject($forms[1], OperationType::Publish)->running()->create();
    $before = contentSnapshot(['odk_forms', 'odk_form_builds', 'odk_operations']);

    $queries = function (Closure $read): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $read();
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    };

    $one = $queries(fn () => FormState::forForms([$forms[1]]));
    $twenty = $queries(fn () => $states = FormState::forForms($forms));
    $states = FormState::forForms($forms);

    Http::assertNothingSent();
    expect($one)->toHaveCount(4)
        ->and($twenty)->toHaveCount(4)
        ->and(implode(' ', $twenty))->not->toMatch('/\b(insert|update|delete)\b/i')
        // The manifest and the mapping of a build are never loaded for a list.
        ->and(implode(' ', $twenty))->not->toContain('`manifest`', '`mapping`', 'select *  from `odk_form_builds`')
        ->and(array_keys($states))->toBe($forms->pluck('id')->all())
        ->and(array_map(fn (FormState $state): string => $state->status()->value, array_values(array_slice($states, 0, 4, true))))->toBe(['draft_ready', 'published', 'draft_ready', 'never_deployed'])
        ->and($states[$forms[1]->id]->current)->not->toBeNull()
        ->and($states[$forms[0]->id]->lastFailure?->code)->toBe('central_unavailable')
        ->and(contentSnapshot(['odk_forms', 'odk_form_builds', 'odk_operations']))->toBe($before)
        ->and(FormState::forForms([]))->toBe([]);
});

it('leaves out a form that no longer exists', function () {
    $form = Form::factory()->create();
    $gone = Form::factory()->create();
    DB::table('odk_forms')->where('id', $gone->id)->delete();

    expect(array_keys(FormState::forForms([$form, $gone])))->toBe([$form->id]);
});
