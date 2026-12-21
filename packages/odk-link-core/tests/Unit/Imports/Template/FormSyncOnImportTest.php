<?php

/*
 * L14, L22 and F6: a changed import brings the forms of active owners in line with the template's modules and
 * marks them as possibly out of date, in its own transaction. It deploys nothing. An inactive owner's form is
 * passed over, and an import that changes nothing marks nothing.
 */

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Stats4sd\OdkLink\Core\Actions\CreateForm;
use Stats4sd\OdkLink\Core\Actions\SyncFormWithTemplate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Jobs\ImportTemplateJob;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\FormModule;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

beforeEach(fn () => prepareImports());

function distributedForm(Template $template, ?Team $team = null): Form
{
    return app(CreateForm::class)->handle(Actor::system('package test'), $template, $team ?? Team::factory()->create());
}

function selection(Form $form, Template $template, string $key): FormModule
{
    return FormModule::query()->where('form_id', $form->id)->where('module_id', baseModule($template, $key)->id)->firstOrFail();
}

/** The form's row and its selections, exactly as stored. */
function storedForm(Form $form): array
{
    return [
        (array) DB::table('odk_forms')->where('id', $form->id)->sole(),
        DB::table('odk_form_modules')->where('form_id', $form->id)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
    ];
}

it('puts the new module after its predecessor in every active form and marks the forms, without deploying anything', function () {
    Http::fake();
    $this->freezeSecond();
    $template = importedTemplate();
    $plain = distributedForm($template);
    $rearranged = distributedForm($template);
    selection($rearranged, $template, 'crops')->update(['included' => false, 'position' => 1]);
    selection($rearranged, $template, 'household')->update(['position' => 2]);
    $build = FormBuild::factory()->deployed()->create(['form_id' => $plain->id, 'template_revision_id' => $template->current_revision_id]);
    $plain->forceFill(['draft_build_id' => $build->id, 'published_build_id' => $build->id])->save();
    Queue::fake();

    $operation = importWorkbook($template, workbookPath('template-v2.xlsx'));
    Queue::assertPushed(ImportTemplateJob::class, 1);
    runImportJob($operation);

    // `assets` follows `household` whatever the form did with `crops`, and no selection moved past another.
    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and(selectionsOf($plain))->toBe(['household', 'assets', 'crops', 'livelihoods', 'closing'])
        ->and(selectionsOf($rearranged))->toBe(['!crops', 'household', 'assets', 'livelihoods', 'closing'])
        ->and(Arr::only($operation->counts, ['forms_synced', 'forms_marked', 'forms_skipped_inactive']))->toEqual(['forms_synced' => 2, 'forms_marked' => 2, 'forms_skipped_inactive' => 0])
        ->and($plain->refresh()->only(['stale_since', 'stale_reason']))->toEqual(['stale_since' => now(), 'stale_reason' => 'template_import'])
        ->and($rearranged->refresh()->stale_reason)->toBe('template_import')
        ->and($plain->only(['draft_build_id', 'published_build_id']))->toBe(['draft_build_id' => $build->id, 'published_build_id' => $build->id])
        ->and(FormBuild::query()->count())->toBe(1)
        ->and(DB::table('odk_operations')->where('id', '<>', $operation->id)->where('type', '<>', 'template_import')->count())->toBe(0);

    Queue::assertCount(1);
    Http::assertNothingSent();
});

it('adds the module in the import\'s own transaction, before the revision becomes current', function () {
    $template = importedTemplate();
    distributedForm($template);
    $statements = [];

    DB::listen(function ($query) use (&$statements) {
        foreach (['insert into `odk_form_modules`' => 'selection added', 'update `odk_forms`' => 'form marked', 'update `odk_templates` set `current_revision_id`' => 'revision made current'] as $start => $what) {
            if (str_starts_with($query->sql, $start)) {
                $statements[] = [$what, DB::transactionLevel() >= 2];
            }
        }
    });

    importWorkbook($template, workbookPath('template-v2.xlsx'));

    expect($statements)->toBe([['selection added', true], ['form marked', true], ['revision made current', true]]);
});

it('keeps a module the team left out left out, through two imports', function () {
    $template = importedTemplate();
    $form = distributedForm($template);
    selection($form, $template, 'livelihoods')->update(['included' => false]);

    importWorkbook($template, workbookPath('template-v2.xlsx'));
    importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->save());

    // `assets` left the workbook again: a form selects it, so it is retired and its selection stays as it was.
    expect(selectionsOf($form))->toBe(['household', 'assets', 'crops', '!livelihoods', 'closing'])
        ->and(baseModule($template, 'assets')->retired_at)->not->toBeNull();
});

it('passes over the forms of an archived team and of a team that is gone, and still imports', function () {
    $template = importedTemplate();
    $active = distributedForm($template);
    $archived = distributedForm($template, $archivedTeam = Team::factory()->create());
    $gone = distributedForm($template, $goneTeam = Team::factory()->create());
    $archivedTeam->update(['archived_at' => now()]);
    $before = [storedForm($archived), storedForm($gone)];

    $this->travel(5)->minutes();
    $operation = asIfTeamWereGone($goneTeam, fn () => importWorkbook($template, workbookPath('template-v2.xlsx')));

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and(Arr::only($operation->counts, ['forms_synced', 'forms_marked', 'forms_skipped_inactive']))->toEqual(['forms_synced' => 1, 'forms_marked' => 1, 'forms_skipped_inactive' => 2])
        ->and([storedForm($archived), storedForm($gone)])->toBe($before)
        ->and(selectionsOf($active))->toBe(['household', 'assets', 'crops', 'livelihoods', 'closing'])
        ->and($active->refresh()->stale_since)->not->toBeNull();
});

it('gives a form that was passed over its module once its owner is active again, by the action or by the next import', function () {
    $template = importedTemplate();
    $first = distributedForm($template, $firstTeam = Team::factory()->create());
    $second = distributedForm($template, $secondTeam = Team::factory()->create());
    Team::query()->whereKey([$firstTeam->id, $secondTeam->id])->update(['archived_at' => now()]);
    importWorkbook($template, workbookPath('template-v2.xlsx'));
    Team::query()->whereKey([$firstTeam->id, $secondTeam->id])->update(['archived_at' => null]);

    app(SyncFormWithTemplate::class)->handle(Actor::system('package test'), $first);
    // The same content again, in different bytes: the template does not change, the form still catches up.
    $operation = importWorkbook($template, WorkbookEditor::open(workbookPath('template-v2.xlsx'))->save());

    expect(selectionsOf($first))->toBe(['household', 'assets', 'crops', 'livelihoods', 'closing'])
        ->and(selectionsOf($second))->toBe(['household', 'assets', 'crops', 'livelihoods', 'closing'])
        ->and($operation->context['report']['changed'])->toBeFalse()
        ->and($operation->counts['forms_marked'])->toBe(1)
        ->and($first->refresh()->stale_reason)->toBe('template_import')
        ->and($second->refresh()->stale_reason)->toBe('template_import');
});

it('marks no form when the same content is imported again in different bytes', function () {
    $template = importedTemplate();
    $form = distributedForm($template);
    $before = storedForm($form);

    $this->travel(1)->hours();
    $operation = importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->save());

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($operation->context['report'])->toMatchArray(['changed' => false, 'identical' => false])
        ->and(Arr::only($operation->counts, ['forms_synced', 'forms_marked']))->toEqual(['forms_synced' => 1, 'forms_marked' => 0])
        ->and(storedForm($form))->toBe($before);
});

it('marks no form and touches none when the upload is identical to the current revision', function () {
    $template = importedTemplate();
    $form = distributedForm($template);
    // A module the form lacks: an identical upload does not even look.
    Module::factory()->create(['template_id' => $template->id, 'key' => 'added_by_hand', 'position' => 9]);
    $before = storedForm($form);

    $this->travel(1)->hours();
    $operation = importWorkbook($template, workbookPath('template-v1.xlsx'));

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($operation->context['report'])->toMatchArray(['changed' => false, 'identical' => true])
        ->and(Arr::only($operation->counts, ['forms_synced', 'forms_marked', 'forms_skipped_inactive']))->toEqual(['forms_synced' => 0, 'forms_marked' => 0, 'forms_skipped_inactive' => 0])
        ->and(storedForm($form))->toBe($before);
});

it('marks the forms for a change that adds no module, and keeps the earliest mark of a form already marked', function () {
    $template = importedTemplate();
    $form = distributedForm($template);
    $alreadyMarked = distributedForm($template);
    $alreadyMarked->forceFill(['stale_since' => '2026-01-05 10:00:00', 'stale_reason' => 'module_settings'])->save();
    $selections = storedForm($form)[1];

    $this->travelTo('2026-03-01 09:00:00');
    $operation = importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->set('survey', 'label::English (en)', 3, 'A new label')->save());

    expect($operation->context['report']['changed'])->toBeTrue()
        ->and($operation->counts['forms_marked'])->toBe(1)
        ->and($form->refresh()->only(['stale_since', 'stale_reason']))->toEqual(['stale_since' => now(), 'stale_reason' => 'template_import'])
        ->and($alreadyMarked->refresh()->stale_since->toDateTimeString())->toBe('2026-01-05 10:00:00')
        ->and($alreadyMarked->stale_reason)->toBe('module_settings')
        ->and(storedForm($form)[1])->toBe($selections);
});
