<?php

/*
 * Proof item "import the same file twice with stable content ids" and F1: an import of content the template
 * already has writes no content row at all, so every id, timestamp, hide and piece of owner text is as it
 * was. A re-saved workbook has other bytes and the same cells, so it takes the full path, not the
 * identical-upload shortcut.
 */

use Stats4sd\OdkLink\Core\Models\HiddenChoice;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

beforeEach(fn () => prepareImports());

it('writes no content row when a re-saved workbook holds the same content', function () {
    $template = importedTemplate();
    $before = contentSnapshotWithoutPointer();

    $this->travel(5)->minutes();
    $operation = importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->save());

    $written = array_filter($operation->counts, fn (int $count, string $counter): bool => $count > 0 && ! in_array($counter, ['warnings'], true), ARRAY_FILTER_USE_BOTH);

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($written)->toBe([])
        ->and($operation->context['report'])->toMatchArray(['changed' => false, 'identical' => false])
        ->and(contentSnapshotWithoutPointer())->toBe($before)
        ->and($template->refresh()->currentRevision->number)->toBe(2);
});

it('keeps the id of every row through a replacement and back', function () {
    $template = importedTemplate();
    $ids = fn (): array => [
        'respondent_name' => baseRow($template, 'respondent_name')->id,
        'closing row' => baseRow($template, '__end:hh_group')->id,
        'crops' => baseModule($template, 'crops')->id,
        'district' => baseList($template, 'district')->id,
        'maize' => baseChoice($template, 'crop_list', 'maize')->id,
    ];
    $before = $ids();

    importWorkbook($template, workbookPath('template-v2.xlsx'));
    expect($ids())->toBe($before);

    importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->save());
    expect($ids())->toBe($before);
});

it('keeps an owner\'s hide and wording of an unfiltered choice through a re-import', function () {
    $template = importedTemplate();
    $team = Team::factory()->create();
    $choice = baseChoice($template, 'crop_list', 'maize');
    $hide = HiddenChoice::factory()->create(['owner_id' => $team->id, 'choice_id' => $choice->id]);
    $wording = Text::factory()->forItem($choice)->ownedBy($team)->create(['language_id' => languageId('en'), 'text' => 'Corn']);

    importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->save());

    expect(baseChoice($template, 'crop_list', 'maize')->id)->toBe($choice->id)
        ->and($hide->fresh()->choice_id)->toBe($choice->id)
        ->and($wording->fresh()->text)->toBe('Corn');
});
