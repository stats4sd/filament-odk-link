<?php

/*
 * F32 and L20, the import's half: what an administrator decided about a module or a list is not in the
 * workbook, so no import sets it or resets it.
 */

use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

beforeEach(fn () => prepareImports());

it('ignores a localisable_module column and says so', function () {
    $path = WorkbookEditor::open(workbookPath('template-v1.xlsx'))->addColumn('survey', 'localisable_module', array_fill(0, 28, 1))->save();

    $template = importedTemplate();
    $before = contentSnapshotWithoutPointer();
    $operation = importWorkbook($template, $path);

    $ignored = importIssues($operation, 'column_ignored');

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($ignored)->toHaveCount(1)
        ->and($ignored[0]->column)->toBe('localisable_module')
        ->and(contentSnapshotWithoutPointer())->toBe($before)
        ->and($template->modules()->where('is_replaceable', true)->orWhere('is_optional', true)->count())->toBe(0);
});

it('keeps a module\'s label and flags and a list\'s permissions through a replacement', function () {
    $template = importedTemplate();
    $crops = baseModule($template, 'crops');
    $crops->update(['label' => 'Crops grown', 'is_optional' => true, 'is_replaceable' => true]);
    $cropList = baseList($template, 'crop_list');
    $cropList->update(['owners_may_add' => true, 'owners_may_hide' => true]);

    importWorkbook($template, workbookPath('template-v2.xlsx'));

    expect($crops->refresh()->only(['label', 'is_optional', 'is_replaceable']))->toBe(['label' => 'Crops grown', 'is_optional' => true, 'is_replaceable' => true])
        ->and($crops->position)->toBe(3)
        ->and($cropList->refresh()->only(['owners_may_add', 'owners_may_hide']))->toBe(['owners_may_add' => true, 'owners_may_hide' => true])
        ->and(baseModule($template, 'assets')->only(['label', 'is_optional', 'is_replaceable']))->toBe(['label' => 'assets', 'is_optional' => false, 'is_replaceable' => false]);
});
