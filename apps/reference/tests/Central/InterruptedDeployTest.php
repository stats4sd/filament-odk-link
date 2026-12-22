<?php

use App\Models\Team;
use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Enums\BuildStep;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Tests\Central\Support\TeamForms;

/*
 * Runbook step 3 (F30, L64): a deploy that died after ODK Central had made the form. What it left here is a
 * build that says it was only built and a form with no draft; what it left on ODK Central is the form and
 * its draft. The next deploy must adopt that, and never ask for the form to be made a second time (409.3).
 */

it('adopts the form and the draft ODK Central already has after a deploy that died, and sends no second form', function () {
    TeamForms::prepare();
    $form = TeamForms::formFor(TeamForms::householdTemplate(), Team::factory()->create(['name' => 'Synthetic Team']));
    TeamForms::deploy($form);
    $build = FormBuild::query()->sole();
    $projectId = TeamForms::projectIdOf($form);
    $before = $this->central->draftOf($projectId, $form->central_form_id);

    // As the worker left it: nothing after the snapshot was recorded.
    DB::table('odk_forms')->where('id', $form->id)->update(['draft_build_id' => null]);
    DB::table('odk_form_builds')->where('id', $build->id)->update(['step' => BuildStep::Built->value, 'progress' => '{}', 'schema' => null, 'deployed_at' => null]);

    $next = null;
    $sent = $this->exchanges->during(function () use (&$next, $form): void {
        $next = TeamForms::deploy($form);
    });

    expect($next->status)->toBe(OperationStatus::Succeeded, TeamForms::outcome($next))
        ->and(TeamForms::writes($sent))->toBe([])
        ->and(FormBuild::query()->count())->toBe(1)
        ->and($form->refresh()->draft_build_id)->toBe($build->id)
        ->and($build->refresh()->step)->toBe(BuildStep::SchemaRead)
        ->and($build->schema)->not->toBeNull()
        ->and($this->central->draftOf($projectId, $form->central_form_id))->toBe($before);
});
