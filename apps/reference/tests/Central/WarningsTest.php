<?php

use App\Models\Team;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Tests\Central\Support\TeamForms;

/*
 * A workbook ODK Central converts with a warning (C6 design 6.2). The core's template has the regional
 * language `French - Senegal (fr-SN)`, which pyxform does not take as a language code: every form built from
 * it is answered with 400.16 first. The warning is kept on the run and the same workbook sent once more.
 */

it('keeps ODK Central\'s warning on the run and sends the workbook once more with the warning waived', function () {
    TeamForms::prepare();
    $form = TeamForms::formFor(TeamForms::householdTemplate(), Team::factory()->create(['name' => 'Synthetic Team']));

    $operation = null;
    $sent = $this->exchanges->during(function () use (&$operation, $form): void {
        $operation = TeamForms::deploy($form);
    });

    $projectId = TeamForms::projectIdOf($form);
    $warnings = $operation->context['central_warnings'] ?? [];

    expect($operation->status)->toBe(OperationStatus::Succeeded, TeamForms::outcome($operation))
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0])->toContain('(fr-SN)')
        // Refused with the warning, then accepted: two uploads, and never a third.
        ->and(array_values(array_filter($sent, fn (string $line): bool => $line === "POST /projects/{$projectId}/forms")))->toHaveCount(2)
        ->and($this->central->draftOf($projectId, $form->central_form_id)['version'])->toBe(TeamForms::draftBuildOf($form)->central_version);
});
