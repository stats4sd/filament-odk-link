<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use Stats4sd\OdkLink\Core\Actions\ImportModuleReplacement;
use Stats4sd\OdkLink\Core\Enums\ManagedBy;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

// F14, F15: nothing imports a workbook because a file was attached. The explicit action does, in one job; the
// job's own cases are in Unit/Jobs/ImportTemplateJobTest.php.
it('creates the template modules (and their template variants) from the workbook', function () {
    prepareImports();
    $template = Template::factory()->create();

    $operation = importWorkbook($template, workbookPath('template-v1.xlsx'));

    $modules = $template->modules()->with('variants')->get();

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($modules)->toHaveCount(4)
        ->and($modules->pluck('key'))->toContain('household', 'crops')
        // one template variant per module, and no owner's
        ->and($modules->every(fn ($module) => $module->variants->count() === 1 && $module->variants[0]->owner_id === null))->toBeTrue()
        ->and(Operation::query()->count())->toBe(1);
});

// L50: an owner replaces a module with the content of a workbook it supplies, by the explicit action.
it('replaces an owner\'s module with the module of a supplied workbook, as the owner\'s content', function () {
    prepareImports();
    $template = importedTemplate();
    $team = Team::factory()->create();
    $form = formOf($template, $team);
    $module = baseModule($template, 'household');
    $module->update(['is_replaceable' => true]);

    $variant = app(ImportModuleReplacement::class)->handle(asSystem(), $form, $module, workbookUpload(workbookPath('template-v2.xlsx')));

    $names = $variant->surveyRows()->orderBy('position')->pluck('name');
    $row = $variant->surveyRows()->where('name', 'n_under5')->sole();

    expect($variant->owner_id)->toBe($team->id)
        ->and($variant->managed_by)->toBe(ManagedBy::Host)
        ->and($names)->toContain('n_under5')->not->toContain('n_children')
        ->and(Text::query()->where('item_type', MorphAliases::aliasFor(SurveyRow::class))->where('item_id', $row->id)->pluck('owner_id')->unique()->all())->toBe([$team->id])
        ->and(resolvedModules($form))->toBe(['household (replacement)', 'crops', 'livelihoods', 'closing'])
        ->and(resolveForm($form)->row('n_under5'))->not->toBeNull()
        // the position of the module in the form is untouched, and the template's own content too
        ->and(baseRow($template, 'n_children')->exists)->toBeTrue()
        ->and(Operation::query()->count())->toBe(1);
});
