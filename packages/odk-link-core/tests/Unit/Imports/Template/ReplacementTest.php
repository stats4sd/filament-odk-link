<?php

/*
 * Proof item "renamed or missing choices", L17, L26 and F28: what a replacement does to content that
 * changed, with the committed revisions v1 and v2.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

beforeEach(fn () => prepareImports());

it('removes what left, creates what is new and reports both renames as possible', function () {
    $template = importedTemplate();
    $wage = baseChoice($template, 'income_src', 'wage');
    $feed = baseChoice($template, 'crop_use', 'feed');
    $nChildren = baseRow($template, 'n_children');

    $operation = importWorkbook($template, workbookPath('template-v2.xlsx'));

    $renames = collect(importIssues($operation, 'possible_rename'))->map(fn ($issue) => "{$issue->params['kind']}:{$issue->params['from']}>{$issue->params['to']}:" . json_encode($issue->params['owner_content']))->sort()->values()->all();

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and(Choice::query()->find($wage->id))->toBeNull()
        ->and(Choice::query()->find($feed->id))->toBeNull()
        ->and(baseChoice($template, 'income_src', 'salary')->id)->not->toBe($wage->id)
        ->and(DB::table('odk_survey_rows')->where('id', $nChildren->id)->exists())->toBeFalse()
        ->and(baseRow($template, 'n_under5')->id)->not->toBe($nChildren->id)
        ->and($renames)->toBe(['choice:wage>salary:false', 'question:n_children>n_under5:false'])
        ->and(baseList($template, 'yn')->choices()->orderBy('position')->pluck('name')->all())->toBe(['1', '0'])
        ->and($template->modules()->orderBy('position')->pluck('key')->all())->toBe(['household', 'assets', 'crops', 'livelihoods', 'closing'])
        ->and(DB::table('odk_texts')->where('item_type', 'odk_choice')->whereIn('item_id', [$wage->id, $feed->id])->count())->toBe(0);
});

it('retires a renamed choice that has an owner\'s wording, keeps that wording and says so', function () {
    $template = importedTemplate();
    $team = Team::factory()->create();
    $wage = baseChoice($template, 'income_src', 'wage');
    $wording = Text::factory()->forItem($wage)->ownedBy($team)->create(['language_id' => languageId('en'), 'text' => 'Paid work']);
    $templateTexts = DB::table('odk_texts')->where('item_type', 'odk_choice')->where('item_id', $wage->id)->whereNull('owner_id')->count();

    $operation = importWorkbook($template, workbookPath('template-v2.xlsx'));

    $rename = collect(importIssues($operation, 'possible_rename'))->firstWhere(fn ($issue) => $issue->params['kind'] === 'choice');
    $retained = collect(importIssues($operation, 'content_retained'))->firstWhere(fn ($issue) => $issue->params['name'] === 'wage');

    expect($wage->refresh()->retired_at)->not->toBeNull()
        ->and($wording->fresh()->text)->toBe('Paid work')
        ->and(DB::table('odk_texts')->where('item_type', 'odk_choice')->where('item_id', $wage->id)->whereNull('owner_id')->count())->toBe($templateTexts)
        ->and($rename->params['owner_content'])->toBeTrue()
        ->and($retained->params)->toMatchArray(['kind' => 'choice', 'in' => 'income_src', 'owners' => [$team->id]])
        ->and($operation->counts['choices_retired'])->toBe(1);
});

it('brings a retired choice back, with its id and the owner\'s wording, when the workbook has it again', function () {
    $template = importedTemplate();
    $team = Team::factory()->create();
    $wage = baseChoice($template, 'income_src', 'wage');
    $wording = Text::factory()->forItem($wage)->ownedBy($team)->create(['language_id' => languageId('en')]);

    importWorkbook($template, workbookPath('template-v2.xlsx'));
    importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->save());

    expect($wage->refresh()->retired_at)->toBeNull()
        ->and($wording->fresh())->not->toBeNull()
        ->and(Choice::query()->where('choice_list_id', $wage->choice_list_id)->where('name', 'salary')->exists())->toBeFalse();
});

it('neither matches nor changes an owner\'s choice of the same name, and reports the collision', function () {
    $template = importedTemplate();
    $team = Team::factory()->create();
    $own = Choice::factory()->ownedBy($team)->create(['choice_list_id' => baseList($template, 'income_src')->id, 'name' => 'salary', 'position' => 9]);
    $before = $own->fresh()->getAttributes();

    $operation = importWorkbook($template, workbookPath('template-v2.xlsx'));

    $collision = importIssues($operation, 'owner_collision');

    expect($own->fresh()->getAttributes())->toBe($before)
        ->and(baseChoice($template, 'income_src', 'salary')->id)->not->toBe($own->id)
        ->and($collision)->toHaveCount(1)
        ->and($collision[0]->params)->toMatchArray(['kind' => 'choice', 'name' => 'salary', 'in' => 'income_src', 'owners' => [$team->id]]);

    // The collision is this import's doing once: the next import of the same content does not repeat it.
    $again = importWorkbook($template, WorkbookEditor::open(workbookPath('template-v2.xlsx'))->save());
    expect(importIssues($again, 'owner_collision'))->toBe([]);
});

it('leaves a form\'s build and its manifest untouched', function () {
    $template = importedTemplate();
    $form = Form::factory()->ownedBy(Team::factory()->create())->create(['template_id' => $template->id]);
    $build = FormBuild::factory()->deployed()->create(['form_id' => $form->id, 'template_revision_id' => $template->current_revision_id]);
    $before = contentSnapshot(['odk_form_builds']);

    importWorkbook($template, workbookPath('template-v2.xlsx'));

    expect(contentSnapshot(['odk_form_builds']))->toBe($before)
        ->and($build->fresh()->template_revision_id)->not->toBe($template->refresh()->current_revision_id);
});

it('keeps a trailing note in its module with its id when rows are added above it', function () {
    $template = importedTemplate();
    $note = baseRow($template, 'end_note');

    $path = WorkbookEditor::open(workbookPath('template-v1.xlsx'))
        ->appendRow('survey', ['module' => 'closing', 'type' => 'text', 'name' => 'last_words', 'label::English (en)' => 'Anything else?', 'label::French (fr)' => 'Autre chose ?', 'label::French - Senegal (fr-SN)' => 'Autre chose ?'])
        ->save();

    $operation = importWorkbook($template, $path);
    $modules = $template->modules()->pluck('key')->all();

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and(baseRow($template, 'end_note')->id)->toBe($note->id)
        ->and(baseRow($template, 'end_note')->module_variant_id)->toBe($note->module_variant_id)
        ->and(baseRow($template, 'last_words')->module_variant_id)->toBe($note->module_variant_id)
        ->and($modules)->toHaveCount(4);
});

it('moves a question to another module without changing its id or its text', function () {
    $template = importedTemplate();
    $row = baseRow($template, 'hh_label');
    $texts = $row->texts()->pluck('id')->all();

    // hh_label is the first row of `closing` (row 28 of the sheet); it joins `livelihoods`, the module above.
    $operation = importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->set('survey', 'module', 28, 'livelihoods')->save());

    $moved = baseRow($template, 'hh_label');

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($moved->id)->toBe($row->id)
        ->and($moved->module_variant_id)->toBe(baseModule($template, 'livelihoods')->templateVariant->id)
        ->and($moved->texts()->pluck('id')->all())->toBe($texts)
        ->and(importIssues($operation, 'possible_rename'))->toBe([]);
});
