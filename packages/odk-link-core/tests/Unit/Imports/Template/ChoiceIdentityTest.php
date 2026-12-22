<?php

/*
 * Proof item "cascade filters", F1, L16 and L17: a template choice is one row for as long as its name and
 * filter say it is the same choice, so everything an owner hung on it stays where it was.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Imports\Template\ImportPlan;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedChoice;
use Stats4sd\OdkLink\Core\Models\HiddenChoice;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

beforeEach(fn () => prepareImports());

it('keeps ids, hides and owner text for an unfiltered choice, for one name under two filters and for an empty filter', function () {
    $template = importedTemplate();
    $team = Team::factory()->create();
    $choices = [
        'unfiltered' => baseChoice($template, 'crop_list', 'beans'),
        'central north' => baseChoice($template, 'district', 'central', 'north'),
        'central south' => baseChoice($template, 'district', 'central', 'south'),
        'empty filter' => baseChoice($template, 'region', 'north', ''),
    ];

    $hung = [];

    foreach ($choices as $label => $choice) {
        $hung[$label] = [
            HiddenChoice::factory()->create(['owner_id' => $team->id, 'choice_id' => $choice->id])->id,
            Text::factory()->forItem($choice)->ownedBy($team)->create(['language_id' => languageId('fr')])->id,
        ];
    }

    $operation = importWorkbook($template, workbookPath('template-v2.xlsx'));

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and(baseChoice($template, 'district', 'central', 'north')->id)->toBe($choices['central north']->id)
        ->and(baseChoice($template, 'district', 'central', 'south')->id)->toBe($choices['central south']->id)
        ->and($choices['central north']->id)->not->toBe($choices['central south']->id);

    foreach ($choices as $label => $choice) {
        expect($choice->fresh()->retired_at)->toBeNull("{$label} was retired")
            ->and(DB::table('odk_hidden_choices')->where('id', $hung[$label][0])->value('choice_id'))->toBe($choice->id)
            ->and(DB::table('odk_texts')->where('id', $hung[$label][1])->value('item_id'))->toBe($choice->id);
    }
});

it('keeps the id of a choice moved to another parent, and updates its filter', function () {
    $template = importedTemplate();
    $upper = baseChoice($template, 'district', 'upper', 'north');

    // `upper` is the third choice of the sheet (row 4): the only choice of that name, so it is the same one.
    $operation = importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->set('choices', 'region', 4, 'south')->save());

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($upper->refresh()->filter_key)->toBe('south')
        ->and($upper->extra)->toBe([['value' => 'south', 'header' => 'region']])
        ->and(baseList($template, 'district')->choices()->where('name', 'upper')->count())->toBe(1);
});

it('treats the one choice of a name left on each side as the same choice, and does not guess between two', function () {
    $template = importedTemplate();
    $north = baseChoice($template, 'district', 'central', 'north');
    $south = baseChoice($template, 'district', 'central', 'south');

    // central/north (row 5) becomes central/east. central/south matches exactly, which leaves one stored and
    // one incoming `central`: the same choice, with a new filter.
    importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->set('choices', 'region', 5, 'east')->save());

    expect(baseChoice($template, 'district', 'central', 'south')->id)->toBe($south->id)
        ->and(baseChoice($template, 'district', 'central', 'east')->id)->toBe($north->id);

    // Both change at once: two candidates on each side, so nothing is matched and both are new.
    importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->set('choices', 'region', 5, 'west')->set('choices', 'region', 6, 'coast')->save());

    expect(DB::table('odk_choices')->whereIn('id', [$north->id, $south->id])->count())->toBe(0)
        ->and(baseList($template, 'district')->choices()->where('name', 'central')->orderBy('position')->pluck('filter_key')->all())->toBe(['west', 'coast']);
});

it('matches stored and incoming choices on name and filter first, then on a name that is alone on both sides', function () {
    $stored = [
        10 => (object) ['name' => 'a', 'filter_key' => ''],
        11 => (object) ['name' => 'b', 'filter_key' => 'x'],
        12 => (object) ['name' => 'c', 'filter_key' => 'x'],
        13 => (object) ['name' => 'c', 'filter_key' => 'y'],
    ];
    $incoming = [
        new ParsedChoice(2, 'a', 'x', 1, [], []),
        new ParsedChoice(3, 'b', 'x', 2, [], []),
        new ParsedChoice(4, 'c', 'y', 3, [], []),
        new ParsedChoice(5, 'c', 'z', 4, [], []),
        new ParsedChoice(6, 'd', '', 5, [], []),
        new ParsedChoice(7, 'e', 'p', 6, [], []),
        new ParsedChoice(8, 'e', 'q', 7, [], []),
    ];
    $stored[14] = (object) ['name' => 'e', 'filter_key' => 'r'];
    $stored[15] = (object) ['name' => 'e', 'filter_key' => 's'];

    $matches = ImportPlan::matchChoices($stored, $incoming);
    ksort($matches);

    // a: alone on both sides. b, c/y: exact. c/z: the one `c` left on each side. d: new. e: two and two, no guess.
    expect($matches)->toBe([0 => 10, 1 => 11, 2 => 13, 3 => 12]);
});
