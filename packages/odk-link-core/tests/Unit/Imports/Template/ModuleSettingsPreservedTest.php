<?php

/*
 * F32 and L20, the import's half: what an administrator decided about a module or a list is not in the
 * workbook, so no import sets it or resets it. `SetModuleSettingsTest` holds the action's half.
 */

use Stats4sd\OdkLink\Core\Actions\CreateForm;
use Stats4sd\OdkLink\Core\Actions\SetChoiceListSettings;
use Stats4sd\OdkLink\Core\Actions\SetModuleSettings;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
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

it('keeps the settings an administrator made with the actions through a replacement, and through the module leaving and coming back', function () {
    $template = importedTemplate();
    $crops = app(SetModuleSettings::class)->handle(Actor::system('package test'), baseModule($template, 'crops'), isOptional: true, isReplaceable: true, label: 'Crops grown');
    $livelihoods = app(SetModuleSettings::class)->handle(Actor::system('package test'), baseModule($template, 'livelihoods'), isOptional: false, isReplaceable: true);
    $cropList = app(SetChoiceListSettings::class)->handle(Actor::system('package test'), baseList($template, 'crop_list'), ownersMayAdd: true, ownersMayHide: false);
    $form = app(CreateForm::class)->handle(Actor::system('package test'), $template, Team::factory()->create());

    $replaced = importWorkbook($template, workbookPath('template-v2.xlsx'));

    expect($replaced->status)->toBe(OperationStatus::Succeeded)
        ->and($crops->refresh()->only(['label', 'is_optional', 'is_replaceable']))->toBe(['label' => 'Crops grown', 'is_optional' => true, 'is_replaceable' => true])
        ->and($crops->position)->toBe(3)
        ->and($livelihoods->refresh()->only(['label', 'is_optional', 'is_replaceable']))->toBe(['label' => 'livelihoods', 'is_optional' => false, 'is_replaceable' => true])
        ->and($cropList->refresh()->only(['owners_may_add', 'owners_may_hide']))->toBe(['owners_may_add' => true, 'owners_may_hide' => false])
        // A module the workbook adds starts mandatory and fixed, and a list it adds with both permissions off.
        ->and(baseModule($template, 'assets')->only(['label', 'is_optional', 'is_replaceable']))->toBe(['label' => 'assets', 'is_optional' => false, 'is_replaceable' => false])
        ->and(baseList($template, 'yn')->only(['owners_may_add', 'owners_may_hide']))->toBe(['owners_may_add' => false, 'owners_may_hide' => false]);

    // `crops` leaves the workbook (rows 13 to 21 of v1) and comes back: the form's selection keeps it, so it
    // is retired, and it returns with what the administrator decided.
    $withoutCrops = WorkbookEditor::open(workbookPath('template-v1.xlsx'));

    foreach (range(21, 13) as $row) {
        $withoutCrops->removeRow('survey', $row);
    }

    $removed = importWorkbook($template, $withoutCrops->save());
    $retiredAt = $crops->refresh()->retired_at;
    $returned = importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->save());

    expect([$removed->status, $returned->status])->toBe([OperationStatus::Succeeded, OperationStatus::Succeeded], json_encode($removed->context['issues'] ?? []))
        ->and($retiredAt)->not->toBeNull()
        ->and($crops->refresh()->only(['label', 'is_optional', 'is_replaceable', 'retired_at']))->toBe(['label' => 'Crops grown', 'is_optional' => true, 'is_replaceable' => true, 'retired_at' => null])
        ->and($cropList->refresh()->only(['owners_may_add', 'owners_may_hide']))->toBe(['owners_may_add' => true, 'owners_may_hide' => false])
        ->and(selectionsOf($form))->toContain('!crops');
});
