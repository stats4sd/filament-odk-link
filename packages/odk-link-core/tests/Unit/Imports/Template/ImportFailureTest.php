<?php

/*
 * Proof item "inject a failure; last good revision and owner data usable", F15 and L55. Wherever an import
 * stops, the template is exactly what its last good revision made it, every owner's content is untouched,
 * the lock is free, no flag is left behind, and the next upload gives exactly its own content.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Stats4sd\OdkLink\Core\Actions\DownloadFile;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Central\UnavailableWorkbookChecker;
use Stats4sd\OdkLink\Core\Central\WorkbookChecker;
use Stats4sd\OdkLink\Core\Events\TemplateImportCompleted;
use Stats4sd\OdkLink\Core\Imports\Template\DefaultDataStructures;
use Stats4sd\OdkLink\Core\Imports\Template\FormModuleSynchroniser;
use Stats4sd\OdkLink\Core\Imports\Template\FormSyncResult;
use Stats4sd\OdkLink\Core\Imports\Template\NullFormModuleSynchroniser;
use Stats4sd\OdkLink\Core\Imports\Template\TemplateImportReport;
use Stats4sd\OdkLink\Core\Imports\Template\WorkbookLoader;
use Stats4sd\OdkLink\Core\Imports\Template\WrittenContent;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedWorkbook;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;
use Stats4sd\OdkLink\Core\Operations\LockKind;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\Central\FakeCentralWorkbookChecker;
use Stats4sd\OdkLink\Core\Tests\Support\DeletionScenarios;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

beforeEach(fn () => prepareImports());

/** The rows of the tables a failed import may add to: its own revision, file and run. Everything else must not move. */
const TABLES_A_FAILED_IMPORT_ADDS_TO = ['odk_template_revisions', 'odk_operations', 'media', 'files'];

dataset('failure points', [
    'the workbook cannot be read' => [fn () => spyOnWorkbookLoader(fn () => throw new RuntimeException('SQLSTATE[HY000] secret path /var/www/storage')), 'template-v2.xlsx', 'unexpected'],
    'the workbook fails the local checks' => [fn () => null, 'malformed/duplicate-choices.xlsx', 'workbook_invalid'],
    'ODK Central rejects the workbook' => [fn () => FakeCentralWorkbookChecker::install()->rejecting('The form could not be converted.'), 'template-v2.xlsx', 'workbook_rejected_by_central'],
    'the data structures fail after the sweep' => [fn () => app()->bind(DefaultDataStructures::class, fn () => new class extends DefaultDataStructures
    {
        public function apply(Template $template, ParsedWorkbook $workbook, WrittenContent $written, TemplateImportReport $report): void
        {
            // The upserts and the sweep have run: v2's new module is there and v1's removed rows are gone.
            expect(DB::table('odk_modules')->where('template_id', $template->id)->where('key', 'assets')->exists())->toBeTrue()
                ->and(DB::table('odk_survey_rows')->where('name', 'asset_count')->exists())->toBeFalse();

            throw new RuntimeException('Deadlock found when trying to get lock');
        }
    }), 'template-v2.xlsx', 'unexpected'],
    'the forms cannot be synchronised, at the last step' => [fn () => app()->bind(FormModuleSynchroniser::class, fn () => new class implements FormModuleSynchroniser
    {
        public function sync(Template $template, ?iterable $forms = null): FormSyncResult
        {
            throw new RuntimeException('The forms could not be synchronised.');
        }
    }), 'template-v2.xlsx', 'unexpected'],
    'the worker is superseded while it reads' => [fn () => spyOnWorkbookLoader(function () {
        test()->travel(20)->minutes();
        operations()->closeExpired();
    }), 'template-v2.xlsx', 'timed_out'],
]);

it('leaves the template, its current revision and every owner\'s content as they were', function (Closure $arrange, string $workbook, string $failureCode) {
    $template = importedTemplate();
    $team = Team::factory()->create();
    DeletionScenarios::teamFormOn($template, $team);
    $currentRevision = $template->currentRevision;

    $content = contentSnapshot();
    $ownerContent = ownerContent();
    $counts = DeletionScenarios::counts();
    $completions = 0;
    Event::listen(TemplateImportCompleted::class, function () use (&$completions) {
        $completions++;
    });

    $arrange();
    $operation = importWorkbook($template, workbookPath($workbook));

    $after = DeletionScenarios::counts();
    $response = app(DownloadFile::class)->handle(Actor::system('test'), $currentRevision->getFirstMedia(TemplateRevision::WORKBOOK_COLLECTION));
    ob_start();
    $response->sendContent();

    expect($operation->status)->toBe(OperationStatus::Failed)
        ->and($operation->failure_code)->toBe($failureCode)
        ->and($completions)->toBe(0)
        ->and(contentSnapshot())->toBe($content)
        ->and(ownerContent())->toBe($ownerContent)
        ->and($template->refresh()->current_revision_id)->toBe($currentRevision->id)
        ->and(ob_get_clean())->toBe(file_get_contents(workbookPath('template-v1.xlsx')))
        ->and(array_diff_key($after, array_flip(TABLES_A_FAILED_IMPORT_ADDS_TO)))->toBe(array_diff_key($counts, array_flip(TABLES_A_FAILED_IMPORT_ADDS_TO)))
        ->and($after['odk_template_revisions'])->toBe($counts['odk_template_revisions'] + 1)
        ->and($after['odk_operations'])->toBe($counts['odk_operations'] + 1)
        ->and(TemplateRevision::query()->findOrFail($operation->context['revision_id'])->imported_at)->toBeNull()
        ->and(operations()->active($template, LockKind::TemplateImport))->toBeNull()
        ->and(json_encode([$operation->errors, $operation->context]))->not->toContain('SQLSTATE', '/var/www', 'Deadlock');
})->with('failure points');

it('gives exactly the next workbook\'s content after a failed import, with no flag left behind', function (Closure $arrange, string $workbook, string $failureCode) {
    $failed = importedTemplate();
    $clean = importedTemplate();

    $arrange();
    expect(importWorkbook($failed, workbookPath($workbook))->failure_code)->toBe($failureCode);

    // Back to the shipped classes, as the next request would have them.
    app()->bind(DefaultDataStructures::class);
    app()->bind(FormModuleSynchroniser::class, NullFormModuleSynchroniser::class);
    app()->bind(WorkbookLoader::class);
    app()->singleton(WorkbookChecker::class, UnavailableWorkbookChecker::class);

    $next = WorkbookEditor::open(workbookPath('template-v2.xlsx'))->save();
    $afterFailure = importWorkbook($failed, $next);
    $straight = importWorkbook($clean, $next);

    $content = fn (Template $template): array => [
        'modules' => $template->modules()->orderBy('position')->get()->map->only(['key', 'position', 'retired_at', 'is_optional', 'is_replaceable'])->all(),
        'rows' => DB::table('odk_survey_rows as r')->join('odk_module_variants as v', 'v.id', '=', 'r.module_variant_id')->join('odk_modules as m', 'm.id', '=', 'v.module_id')
            ->where('m.template_id', $template->id)->orderBy('m.position')->orderBy('r.position')
            ->get(['m.key', 'r.name', 'r.type', 'r.path', 'r.position', 'r.default', 'r.retired_at'])->map(fn ($row) => (array) $row)->all(),
        'choices' => DB::table('odk_choices as c')->join('odk_choice_lists as l', 'l.id', '=', 'c.choice_list_id')
            ->where('l.template_id', $template->id)->orderBy('l.list_name')->orderBy('c.position')
            ->get(['l.list_name', 'c.name', 'c.filter_key', 'c.position', 'c.retired_at'])->map(fn ($row) => (array) $row)->all(),
        'attachments' => $template->attachments()->orderBy('name')->pluck('name')->all(),
        'paths' => $template->dataMappings()->orderBy('path')->pluck('path')->all(),
    ];

    expect($afterFailure->status)->toBe(OperationStatus::Succeeded)
        ->and($content($failed))->toBe($content($clean))
        ->and(array_diff_key($afterFailure->counts, ['warnings' => 0]))->toBe(array_diff_key($straight->counts, ['warnings' => 0]))
        ->and($failed->refresh()->currentRevision->number)->toBe(3);
})->with('failure points');
