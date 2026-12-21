<?php

/*
 * Proof item "unlinked attachments", F16, F26 and L56: a file a question names is a definition of the
 * template. It has a source from the start, is never an error while unlinked, and what an administrator
 * linked is never undone by an import. Also the last case of the old XlsformTemplateChoiceListImportTest.
 */

use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Enums\AttachmentSource;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Support\StoredFiles;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

beforeEach(fn () => prepareImports());

/** The names of the files an import reported as unlinked. */
function unlinkedNames(object $operation): array
{
    return collect(importIssues($operation, 'attachment_unlinked'))->map(fn ($issue) => $issue->params['name'])->sort()->values()->all();
}

/** v1 without the `farm` question (row 9 of the survey sheet), the only one that names farms.csv. */
function v1WithoutFarm(): string
{
    return WorkbookEditor::open(workbookPath('template-v1.xlsx'))->removeRow('survey', 9)->save();
}

it('records the file a select_one_from_file row needs as an attachment of the template', function () {
    $template = Template::factory()->create();
    $path = WorkbookBuilder::small()->survey([
        ['module' => 'people', 'type' => 'select_one_from_file households.csv', 'name' => 'household', 'label::' . WorkbookBuilder::ENGLISH => 'Household'],
    ])->path();

    $operation = importWorkbook($template, $path);

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($template->attachments()->pluck('name')->all())->toBe(['households.csv'])
        ->and(baseRow($template, 'household')->attachment_name)->toBe('households.csv');
});

it('creates each named file once, unlinked, with a source and a warning, and still succeeds', function () {
    $template = importedTemplate();
    $operation = $template->operations()->firstOrFail();
    $attachments = $template->attachments()->orderBy('id')->get();

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($attachments->pluck('name')->all())->toBe(['villages.csv', 'farms.csv', 'logo.png'])
        ->and($attachments->every(fn (TemplateAttachment $attachment) => $attachment->source === AttachmentSource::File && $attachment->getMedia(TemplateAttachment::FILE_COLLECTION)->isEmpty()))->toBeTrue()
        ->and(unlinkedNames($operation))->toBe(['farms.csv', 'logo.png', 'villages.csv'])
        ->and(collect(importIssues($operation, 'attachment_unlinked'))->firstWhere(fn ($issue) => $issue->params['name'] === 'logo.png')->params['referenced_by'])->toBe(['livelihoods_note'])
        ->and(Schema::hasColumn('odk_template_attachments', 'swept'))->toBeFalse();
});

it('keeps what was linked through a replacement and stops warning about it', function () {
    $template = importedTemplate();
    $villages = $template->attachments()->where('name', 'villages.csv')->firstOrFail();
    $farms = $template->attachments()->where('name', 'farms.csv')->firstOrFail();
    $logo = $template->attachments()->where('name', 'logo.png')->firstOrFail();

    $villages->update(['source' => AttachmentSource::ChoiceList, 'choice_list_id' => baseList($template, 'district')->id]);
    $farms->update(['source' => AttachmentSource::EntityList, 'entity_list_name' => 'farms']);
    $media = StoredFiles::store($logo, TemplateAttachment::FILE_COLLECTION, 'logo.png');

    $operation = importWorkbook($template, workbookPath('template-v2.xlsx'));

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and(unlinkedNames($operation))->toBe([])
        ->and($villages->fresh()->only(['source', 'choice_list_id']))->toBe(['source' => AttachmentSource::ChoiceList, 'choice_list_id' => baseList($template, 'district')->id])
        ->and($farms->fresh()->only(['source', 'entity_list_name']))->toBe(['source' => AttachmentSource::EntityList, 'entity_list_name' => 'farms'])
        ->and($logo->fresh()->getFirstMedia(TemplateAttachment::FILE_COLLECTION)->id)->toBe($media->id);
});

it('removes an unlinked definition once no question names its file', function () {
    $template = importedTemplate();

    $operation = importWorkbook($template, v1WithoutFarm());

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($template->attachments()->orderBy('id')->pluck('name')->all())->toBe(['villages.csv', 'logo.png'])
        ->and($operation->counts['attachments_removed'])->toBe(1)
        ->and(importIssues($operation, 'attachment_unreferenced'))->toBe([]);
});

it('keeps a linked definition no question names any more, and reports it', function () {
    $template = importedTemplate();
    $farms = $template->attachments()->where('name', 'farms.csv')->firstOrFail();
    $farms->update(['source' => AttachmentSource::EntityList, 'entity_list_name' => 'farms']);

    $operation = importWorkbook($template, v1WithoutFarm());

    $unreferenced = importIssues($operation, 'attachment_unreferenced');

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($farms->fresh())->not->toBeNull()
        ->and($unreferenced)->toHaveCount(1)
        ->and($unreferenced[0]->params['name'])->toBe('farms.csv');
});

it('keeps a list an attachment is generated from when the list leaves the workbook', function () {
    $template = importedTemplate();
    $cropUse = baseList($template, 'crop_use');
    $template->attachments()->where('name', 'villages.csv')->firstOrFail()->update(['source' => AttachmentSource::ChoiceList, 'choice_list_id' => $cropUse->id]);

    // crop_uses (row 16) stops being a select and the three crop_use choices (rows 11 to 13) leave.
    $path = WorkbookEditor::open(workbookPath('template-v1.xlsx'))
        ->set('survey', 'type', 16, 'text')
        ->removeRow('choices', 13)->removeRow('choices', 12)->removeRow('choices', 11)
        ->save();

    $operation = importWorkbook($template, $path);

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($cropUse->refresh()->retired_at)->not->toBeNull()
        ->and($cropUse->choices()->count())->toBe(3);
});
