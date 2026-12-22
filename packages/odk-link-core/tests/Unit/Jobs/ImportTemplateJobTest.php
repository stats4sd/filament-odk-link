<?php

/*
 * Section 7.3, F15, F21, U30 and the old HandleXlsformTemplateAddedTest: the one job of an import. It reads
 * and checks outside any write, applies everything in one, and touches nothing but the template.
 */

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Stats4sd\OdkLink\Core\Actions\ImportTemplate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\WorkbookChecker;
use Stats4sd\OdkLink\Core\Enums\RevisionState;
use Stats4sd\OdkLink\Core\Events\OperationFailed;
use Stats4sd\OdkLink\Core\Events\TemplateImportCompleted;
use Stats4sd\OdkLink\Core\Events\TemplateImportFailed;
use Stats4sd\OdkLink\Core\Imports\Template\TemplateContentWriter;
use Stats4sd\OdkLink\Core\Imports\Template\WrittenContent;
use Stats4sd\OdkLink\Core\Jobs\ImportTemplateJob;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\Central\FakeCentralWorkbookChecker;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

beforeEach(fn () => prepareImports());

function queuedImport(Template $template, string $path): Operation
{
    Queue::fake();

    return app(ImportTemplate::class)->handle(Actor::system('package test'), $template, workbookUpload($path));
}

it('creates the modules and their template variants from the workbook', function () {
    $template = Template::factory()->create();
    $operation = runImportJob(queuedImport($template, workbookPath('template-v1.xlsx')));

    $modules = $template->modules()->with('variants')->orderBy('position')->get();

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($modules->pluck('key')->all())->toBe(['household', 'crops', 'livelihoods', 'closing'])
        ->and($modules->every(fn ($module) => $module->variants->count() === 1 && $module->variants[0]->owner_id === null))->toBeTrue()
        ->and($operation->counts)->toMatchArray(['modules_created' => 4, 'rows_created' => 28, 'lists_created' => 5, 'choices_created' => 15, 'errors' => 0])
        ->and($operation->step)->toBe('applied');
});

it('carries only ids, on the operations queue', function () {
    $template = Template::factory()->ownedBy(Team::factory()->create())->create();
    queuedImport($template, workbookPath('template-v1.xlsx'));

    Queue::assertPushed(ImportTemplateJob::class, function (ImportTemplateJob $job) use ($template) {
        return get_object_vars($job)['subjectId'] === $template->id
            && $job->ownerId === $template->owner_id
            && $job->subjectType === 'odk_template'
            && $job->tries === 1
            && ! str_contains(serialize($job), 'Stats4sd\\OdkLink\\Core\\Models');
    });
});

it('completes with one event after its transaction, and starts nothing else', function () {
    Http::fake();
    $template = importedTemplate();
    $form = Form::factory()->ownedBy(Team::factory()->create())->create(['template_id' => $template->id]);
    $build = FormBuild::factory()->deployed()->create(['form_id' => $form->id, 'template_revision_id' => $template->current_revision_id]);
    $form->forceFill(['draft_build_id' => $build->id, 'published_build_id' => $build->id])->save();
    $formBefore = Arr::except($form->fresh()->getAttributes(), ['stale_since', 'stale_reason']);

    $operation = queuedImport($template, workbookPath('template-v2.xlsx'));
    Event::fake([TemplateImportCompleted::class, TemplateImportFailed::class]);
    runImportJob($operation);

    Event::assertDispatchedTimes(TemplateImportCompleted::class, 1);
    Event::assertDispatched(TemplateImportCompleted::class, fn (TemplateImportCompleted $event) => $event->templateId === $template->id
        && $event->operationId === $operation->id
        && $event->revisionNumber === 2
        && $event->revisionId === $template->refresh()->current_revision_id
        && $event->changed
        && $event->warnings === $operation->counts['warnings']
        && $event->ownerId === null);
    Event::assertNotDispatched(TemplateImportFailed::class);
    Queue::assertCount(1);
    Http::assertNothingSent();

    expect(Operation::query()->where('id', '>', $operation->id)->count())->toBe(0)
        // The form is marked as possibly out of date, and nothing else about it moves: no build, no pointer.
        ->and(Arr::except($form->fresh()->getAttributes(), ['stale_since', 'stale_reason']))->toBe($formBefore)
        ->and($form->fresh()->stale_reason)->toBe('template_import')
        ->and(FormBuild::query()->count())->toBe(1)
        ->and($build->fresh()->template_revision_id)->not->toBe($template->current_revision_id);
});

it('records a failed run with its code, leaves the revision failed and the template on its previous one', function () {
    $template = importedTemplate();
    $current = $template->current_revision_id;
    Event::fake([TemplateImportCompleted::class, TemplateImportFailed::class]);

    $operation = importWorkbook($template, workbookPath('malformed/or-other.xlsx'));
    $revision = TemplateRevision::query()->findOrFail($operation->context['revision_id']);

    expect($operation->status)->toBe(OperationStatus::Failed)
        ->and($operation->failure_code)->toBe('workbook_invalid')
        ->and($operation->step)->toBe('validated')
        ->and($revision->state())->toBe(RevisionState::Failed)
        ->and($template->refresh()->current_revision_id)->toBe($current)
        ->and(collect(importIssues($operation))->filter->isError()->pluck('code')->all())->toBe(['or_other_unsupported'])
        ->and($operation->counts)->toMatchArray(['errors' => 1]);

    Event::assertDispatchedTimes(TemplateImportFailed::class, 1);
    Event::assertDispatched(TemplateImportFailed::class, fn (TemplateImportFailed $event) => $event->templateId === $template->id
        && $event->revisionId === $revision->id
        && $event->operationId === $operation->id
        && $event->failureCode === 'workbook_invalid');
    Event::assertNotDispatched(TemplateImportCompleted::class);
});

it('fails the import, and leaves the template as it was, when ODK Central did not check the workbook', function (Closure $arrange, string $reason, ?array $central) {
    $template = importedTemplate();
    $current = $template->current_revision_id;
    $before = contentSnapshot();
    $ownerContent = ownerContent();
    $arrange();

    $operation = importWorkbook($template, workbookPath('template-v2.xlsx'));

    expect($operation->status)->toBe(OperationStatus::Failed)
        ->and($operation->failure_code)->toBe('central_check_unavailable')
        ->and($operation->step)->toBe('checking_with_central')
        ->and($operation->errors[0]['params'])->toBe(['reason' => $reason])
        ->and($operation->errors[0]['central'])->toBe($central)
        ->and($operation->cause_key)->toBe('global:central_check_unavailable')
        ->and($template->refresh()->current_revision_id)->toBe($current)
        ->and(TemplateRevision::query()->findOrFail($operation->context['revision_id'])->state())->toBe(RevisionState::Failed)
        ->and(contentSnapshot())->toBe($before)
        ->and(ownerContent())->toBe($ownerContent);
})->with([
    'ODK Central is not configured' => [fn () => FakeCentralWorkbookChecker::install()->notConfigured(), 'not_configured', null],
    'ODK Central cannot be reached' => [fn () => FakeCentralWorkbookChecker::install()->unavailable(), 'unavailable', ['status' => 503]],
]);

it('imports a workbook that the shipped checker sends to ODK Central, on the check form of the platform project', function () {
    $central = (new FakeOdkCentral)->fake();
    config()->set('odk-link.odk.platform_project_id', null);
    app()->forgetInstance(WorkbookChecker::class);

    $template = importedTemplate();
    $operation = $template->operations()->firstOrFail();
    $project = Project::query()->where('owner_key', 0)->sole();

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($central->requests('POST', '/projects'))->toHaveCount(1)
        ->and($central->requests('POST', "/projects/{$project->central_project_id}/forms"))->toHaveCount(1)
        ->and($central->requests('POST', '*/draft/publish'))->toBe([])
        ->and($template->modules()->count())->toBe(4);
});

it('announces an import failure only for a template import', function () {
    Event::fake([TemplateImportFailed::class]);
    $form = Form::factory()->create();

    event(new OperationFailed(1, 'deploy', 'odk_form', $form->id, null, 'unexpected', null));

    Event::assertNotDispatched(TemplateImportFailed::class);
});

it('has a sentence for every failure code of an import, and none that names an exception', function (string $code) {
    $message = (new OperationFailure($code, ['errors' => 3]))->message();

    expect($message)->not->toBe((new OperationFailure('unexpected'))->message())
        ->and($message)->not->toContain('odk-link::', 'Exception', ':errors');
})->with([
    ImportTemplateJob::WorkbookInvalid,
    ImportTemplateJob::RejectedByCentral,
    ImportTemplateJob::CentralCheckUnavailable,
    ImportTemplateJob::RevisionMissing,
]);

it('keeps at most import.max_stored_issues issues on the run, errors first, and counts the rest', function () {
    config()->set('odk-link.import.max_stored_issues', 3);
    $english = WorkbookBuilder::ENGLISH;
    $rows = [];

    foreach (range(1, 6) as $number) {
        $rows[] = ['module' => 'people', 'type' => 'text', 'name' => "bad name {$number}", "label::{$english}" => "Question {$number}"];
    }

    $operation = importWorkbook(Template::factory()->create(), WorkbookBuilder::small()->survey($rows)->path());

    expect($operation->failure_code)->toBe('workbook_invalid')
        ->and($operation->context['issues'])->toHaveCount(3)
        ->and(collect($operation->context['issues'])->pluck('severity')->unique()->all())->toBe(['error'])
        ->and($operation->counts['errors'])->toBe(6)
        ->and($operation->context['issues_omitted'])->toBe($operation->counts['errors'] + $operation->counts['warnings'] - 3);
});

it('stores author-typed text only as issue parameters, never in a message of the run', function () {
    $operation = importWorkbook(Template::factory()->create(), WorkbookBuilder::small()->survey([
        ['module' => 'people', 'type' => 'text', 'name' => '<script>alert(1)</script>', 'label::' . WorkbookBuilder::ENGLISH => 'Name'],
    ])->path());

    expect(json_encode($operation->errors))->not->toContain('script')
        ->and((new OperationFailure($operation->failure_code, ['errors' => 1]))->message())->not->toContain('script')
        ->and(json_encode($operation->context['issues']))->toContain('script');
});

it('stops a superseded worker before it writes any content, and lets the successor\'s result stand', function () {
    $template = importedTemplate();
    $before = contentSnapshot();
    $first = queuedImport($template, workbookPath('template-v2.xlsx'));
    $second = null;

    $writer = new class extends TemplateContentWriter
    {
        public int $calls = 0;

        public function write(...$arguments): WrittenContent
        {
            $this->calls++;

            return parent::write(...$arguments);
        }
    };
    app()->instance(TemplateContentWriter::class, $writer);

    // While the first worker waits on ODK Central its run expires and a new upload takes the template over.
    $checker = FakeCentralWorkbookChecker::install();
    $checker->during = function () use ($template, &$second) {
        test()->travel(20)->minutes();
        $second = app(ImportTemplate::class)->handle(Actor::system('package test'), $template, workbookUpload(WorkbookEditor::open(workbookPath('template-v1.xlsx'))->save()));
    };

    runImportJob($first);
    $checker->during = null;

    expect($first->status)->toBe(OperationStatus::Failed)
        ->and($first->failure_code)->toBe('timed_out')
        ->and($writer->calls)->toBe(0)
        ->and(contentSnapshot())->toBe($before)
        ->and($second->refresh()->status)->toBe(OperationStatus::Queued);

    runImportJob($second);

    expect($second->status)->toBe(OperationStatus::Succeeded)
        ->and($writer->calls)->toBe(1)
        ->and($template->refresh()->current_revision_id)->toBe($second->context['revision_id'])
        ->and(TemplateRevision::query()->findOrFail($first->context['revision_id'])->state())->toBe(RevisionState::Failed);
});

it('does nothing when its run was already taken by another worker', function () {
    $template = Template::factory()->create();
    $operation = queuedImport($template, workbookPath('template-v1.xlsx'));
    $loader = spyOnWorkbookLoader();
    operations()->claim($operation->id);

    runImportJob($operation);

    expect($loader->calls)->toBe(0)
        ->and($operation->status)->toBe(OperationStatus::Running)
        ->and($template->modules()->count())->toBe(0);
});

it('fails the run of a template whose owner was archived while it was queued', function () {
    $team = Team::factory()->create();
    $template = Template::factory()->ownedBy($team)->create();
    $operation = queuedImport($template, workbookPath('template-v1.xlsx'));
    $team->forceFill(['archived_at' => now()])->save();

    expect(runImportJob($operation)->failure_code)->toBe('owner_inactive')
        ->and(DB::table('odk_modules')->count())->toBe(0);
});
