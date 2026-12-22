<?php

/*
 * Revisions are the history of what was uploaded. The proof item "identical upload adds history only", and
 * F34: an earlier revision's file is there and downloads whatever happens to a later one.
 */

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Stats4sd\OdkLink\Core\Actions\DownloadFile;
use Stats4sd\OdkLink\Core\Actions\ImportTemplate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\RevisionState;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

beforeEach(fn () => prepareImports());

function downloadedBytes(TemplateRevision $revision): string
{
    $response = app(DownloadFile::class)->handle(Actor::system('package test'), $revision->getFirstMedia(TemplateRevision::WORKBOOK_COLLECTION));

    ob_start();
    $response->sendContent();

    return (string) ob_get_clean();
}

it('adds history only for an upload identical to the current revision', function () {
    $template = importedTemplate();
    $before = contentSnapshotWithoutPointer();
    $loader = spyOnWorkbookLoader();

    $this->travel(5)->minutes();
    $operation = importWorkbook($template, workbookPath('template-v1.xlsx'));

    $revisions = $template->revisions()->orderBy('number')->get();

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($loader->calls)->toBe(0)
        ->and($operation->context['report'])->toBe(['changed' => false, 'identical' => true, 'central_checked' => false])
        ->and($revisions->pluck('number')->all())->toBe([1, 2])
        ->and($revisions[0]->checksum)->toBe($revisions[1]->checksum)
        ->and($template->refresh()->current_revision_id)->toBe($revisions[1]->id)
        ->and($revisions[1]->imported_at)->not->toBeNull()
        ->and($template->operations()->where('status', OperationStatus::Succeeded)->count())->toBe(2)
        ->and(contentSnapshotWithoutPointer())->toBe($before)
        ->and($revisions[0]->getFirstMedia(TemplateRevision::WORKBOOK_COLLECTION))->not->toBeNull()
        ->and($revisions[1]->getFirstMedia(TemplateRevision::WORKBOOK_COLLECTION))->not->toBeNull();
});

it('numbers revisions from one per template and records the checksum and the cleaned file name', function () {
    $first = importedTemplate();
    $second = Template::factory()->create();
    importWorkbook($second, workbookPath('template-v1.xlsx'), originalName: "..\\..\\secret/\x07My survey.xlsx");
    importWorkbook($second, workbookPath('template-v2.xlsx'));

    $revision = $second->revisions()->orderBy('number')->firstOrFail();
    $media = $revision->getFirstMedia(TemplateRevision::WORKBOOK_COLLECTION);

    expect($first->revisions()->pluck('number')->all())->toBe([1])
        ->and($second->revisions()->orderBy('number')->pluck('number')->all())->toBe([1, 2])
        ->and($revision->checksum)->toBe(hash_file('sha256', workbookPath('template-v1.xlsx')))
        ->and($revision->original_filename)->toBe('My survey.xlsx')
        ->and($media->file_name)->toBe("template-{$second->id}-r1.xlsx")
        ->and($media->disk)->toBe('local');
});

it('keeps and serves the first revision while the second is queued and after it is imported', function () {
    $template = importedTemplate();
    $first = $template->currentRevision;
    $bytes = file_get_contents(workbookPath('template-v1.xlsx'));

    Queue::fake();
    $operation = app(ImportTemplate::class)->handle(Actor::system('package test'), $template, workbookUpload(workbookPath('template-v2.xlsx')));
    $second = TemplateRevision::query()->findOrFail($operation->context['revision_id']);

    expect($operation->status)->toBe(OperationStatus::Queued)
        ->and($second->state())->toBe(RevisionState::Pending)
        ->and($first->state())->toBe(RevisionState::Current)
        ->and($template->refresh()->current_revision_id)->toBe($first->id)
        ->and(downloadedBytes($first))->toBe($bytes);

    runImportJob($operation);

    expect($second->refresh()->state())->toBe(RevisionState::Current)
        ->and($first->refresh()->state())->toBe(RevisionState::Imported)
        ->and(downloadedBytes($first))->toBe($bytes)
        ->and(downloadedBytes($second))->toBe(file_get_contents(workbookPath('template-v2.xlsx')));
});

it('reports a revision whose import failed as failed and one with no run as abandoned', function () {
    $template = importedTemplate();
    $failed = importWorkbook($template, workbookPath('malformed/duplicate-choices.xlsx'));
    $revision = TemplateRevision::query()->findOrFail($failed->context['revision_id']);
    $orphan = TemplateRevision::factory()->create(['template_id' => $template->id, 'number' => 9]);

    expect($revision->state())->toBe(RevisionState::Failed)
        ->and($revision->imported_at)->toBeNull()
        ->and($orphan->state())->toBe(RevisionState::Abandoned);
});

it('fails with revision_missing when the stored workbook is gone, and leaves the template alone', function () {
    $template = importedTemplate();
    $before = contentSnapshot();

    Queue::fake();
    $operation = app(ImportTemplate::class)->handle(Actor::system('package test'), $template, workbookUpload(workbookPath('template-v2.xlsx')));
    $media = TemplateRevision::query()->findOrFail($operation->context['revision_id'])->getFirstMedia(TemplateRevision::WORKBOOK_COLLECTION);
    Storage::disk('local')->delete($media->getPathRelativeToRoot());

    runImportJob($operation);

    expect($operation->status)->toBe(OperationStatus::Failed)
        ->and($operation->failure_code)->toBe('revision_missing')
        ->and((new OperationFailure('revision_missing'))->message())->toContain('Upload it again')
        ->and(contentSnapshot())->toBe($before);
});

it('fails with revision_missing when the stored bytes are not the ones that were uploaded', function () {
    $template = Template::factory()->create();

    Queue::fake();
    $operation = app(ImportTemplate::class)->handle(Actor::system('package test'), $template, workbookUpload(WorkbookBuilder::small()->path()));
    $media = TemplateRevision::query()->findOrFail($operation->context['revision_id'])->getFirstMedia(TemplateRevision::WORKBOOK_COLLECTION);
    Storage::disk('local')->put($media->getPathRelativeToRoot(), file_get_contents(workbookPath('template-v1.xlsx')));

    expect(runImportJob($operation)->failure_code)->toBe('revision_missing')
        ->and($template->modules()->count())->toBe(0);
});
