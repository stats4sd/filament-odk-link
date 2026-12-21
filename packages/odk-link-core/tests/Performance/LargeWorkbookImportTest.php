<?php

/*
 * Section 10 and F15: a four-language, 400-question workbook against the old code, which took 41 seconds for
 * a first import and 47,519 queries for a re-import of the same content.
 *
 * The workbook is built here by `WorkbookBuilder::large()`; nothing binary is committed. The query counts are
 * deterministic and are the real gate. The time and memory limits are loose enough for a slow CI runner: they
 * catch a change of order of magnitude, not a regression of a few per cent.
 *
 * It runs in the normal suite (about three seconds). `vendor/bin/pest --group=performance` runs it alone, and
 * prints the measurements with `ODK_LINK_PRINT_PERFORMANCE=1`.
 */

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Stats4sd\OdkLink\Core\Actions\CreateForm;
use Stats4sd\OdkLink\Core\Actions\InspectTemplateWorkbook;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

pest()->group('performance');

const LARGE_WORKBOOK_LANGUAGES = ['en', 'fr', 'es', 'pt'];

beforeEach(function () {
    prepareImports();
    installImportLanguages(LARGE_WORKBOOK_LANGUAGES);
    Queue::fake();
});

/** The large workbook, and the same one with 40 questions and 20 choices changed. Built once per process. */
function largeWorkbook(bool $revised = false): string
{
    static $paths = [];

    return $paths[$revised] ??= WorkbookBuilder::large(relabelQuestions: $revised ? 40 : 0, relabelChoices: $revised ? 20 : 0)->path();
}

/**
 * Runs the closure and measures it: the queries it issued, the tables it wrote to, the seconds it took and
 * the memory it needed above what was in use when it began.
 *
 * @return array{queries: int, writes: array<string, int>, seconds: float, megabytes: float}
 */
function measured(string $what, Closure $work): array
{
    $queries = 0;
    $writes = [];

    DB::listen(function (QueryExecuted $query) use (&$queries, &$writes) {
        $queries++;

        if (preg_match('/^(?:insert into|update|delete from) `?(\w+)`?/i', ltrim($query->sql), $write) === 1) {
            $writes[$write[1]] = ($writes[$write[1]] ?? 0) + 1;
        }
    });

    gc_collect_cycles();
    memory_reset_peak_usage();
    $baseline = memory_get_usage(true);
    $started = hrtime(true);

    $work();

    $measurement = [
        'queries' => $queries,
        'writes' => $writes,
        'seconds' => round((hrtime(true) - $started) / 1e9, 2),
        'megabytes' => round((memory_get_peak_usage(true) - $baseline) / 1048576, 1),
    ];

    DB::getEventDispatcher()->forget(QueryExecuted::class);

    if (getenv('ODK_LINK_PRINT_PERFORMANCE')) {
        fwrite(STDERR, sprintf("\n%s: %d queries, %.2f s, %.1f MB above baseline, writes %s\n", $what, $measurement['queries'], $measurement['seconds'], $measurement['megabytes'], json_encode($writes)));
    }

    return $measurement;
}

/** Uploads the workbook and measures the job that imports it, as one worker runs it. */
function measuredImport(string $what, Template $template, string $path): array
{
    $operation = importWorkbook($template, $path);
    $measurement = measured($what, fn () => runImportJob($operation));

    expect($operation->refresh()->status)->toBe(OperationStatus::Succeeded, json_encode([$operation->errors, array_slice($operation->context['issues'] ?? [], 0, 5)]));

    return [...$measurement, 'operation' => $operation];
}

/** The writes of a measurement that went to a table holding template or owner content. */
function contentWrites(array $measurement): array
{
    return array_intersect_key($measurement['writes'], array_flip(array_diff(IMPORT_CONTENT_TABLES, ['odk_templates'])));
}

it('builds the workbook the thresholds are stated for', function () {
    $workbook = parseWorkbook(largeWorkbook(), LARGE_WORKBOOK_LANGUAGES);
    $rows = array_merge(...array_map(fn ($module) => $module->rows, $workbook->modules));
    $questions = array_filter($rows, fn ($row) => ! $row->isClosing && ! in_array($row->baseType, ['begin_group', 'begin_repeat'], true));

    expect(workbookErrorCodes(largeWorkbook(), LARGE_WORKBOOK_LANGUAGES))->toBe([])
        ->and($questions)->toHaveCount(400)
        ->and($workbook->modules)->toHaveCount(10)
        ->and(array_map(fn ($language) => $language->tag, $workbook->languages))->toBe(LARGE_WORKBOOK_LANGUAGES)
        ->and($workbook->choiceLists)->toHaveCount(40)
        ->and(array_sum(array_map(fn ($list) => count($list->choices), $workbook->choiceLists)))->toBe(320)
        ->and(array_map(fn ($repeat) => $repeat->path, $workbook->repeats))->toBe(['/group_0/repeat_0', '/group_1/repeat_1', '/group_2/repeat_2', '/group_2/repeat_2/repeat_2_inner'])
        ->and(array_map(fn ($attachment) => $attachment->name, $workbook->attachments))->toEqualCanonicalizing(['places.csv', 'logo.png'])
        ->and($workbook->choiceLists[1]->filterFields)->toBe(['parent'])
        ->and(array_sum(array_map(fn ($row) => count($row->texts), $rows)))->toBeGreaterThan(2300)
        ->and(array_sum(array_map(fn ($list) => array_sum(array_map(fn ($choice) => count($choice->texts), $list->choices)), $workbook->choiceLists)))->toBe(1280);
});

it('imports the large workbook for the first time within the limits', function () {
    $first = measuredImport('First import', Template::factory()->create(), largeWorkbook());

    expect($first['queries'])->toBeLessThanOrEqual(250)
        ->and($first['seconds'])->toBeLessThan(10.0)
        ->and($first['megabytes'])->toBeLessThan(128.0)
        ->and($first['operation']->counts)->toMatchArray(['modules_created' => 10, 'rows_created' => 428, 'lists_created' => 40, 'choices_created' => 320, 'texts_created' => 3633]);
});

it('imports the same content again, in different bytes, with no write to a content table', function () {
    $template = Template::factory()->create();
    measuredImport('First import (not measured)', $template, largeWorkbook());

    $again = measuredImport('Re-import of the same content', $template, WorkbookEditor::open(largeWorkbook())->save());

    expect($again['operation']->context['report'])->toMatchArray(['changed' => false, 'identical' => false])
        ->and($again['queries'])->toBeLessThanOrEqual(60)
        ->and(contentWrites($again))->toBe([])
        ->and($again['seconds'])->toBeLessThan(5.0)
        ->and($again['megabytes'])->toBeLessThan(128.0);
});

it('replaces the large workbook within the limits, and fifty forms on the template cost at most twelve more queries', function () {
    $alone = Template::factory()->create();
    $distributed = Template::factory()->create();
    measuredImport('First import (not measured)', $alone, largeWorkbook());
    measuredImport('First import (not measured)', $distributed, largeWorkbook());

    foreach (Team::factory()->count(50)->create() as $team) {
        app(CreateForm::class)->handle(Actor::system('package test'), $distributed->refresh(), $team);
    }

    $withoutForms = measuredImport('Replacement, 40 questions and 20 choices changed', $alone, largeWorkbook(revised: true));
    $withForms = measuredImport('The same replacement with 50 forms', $distributed, largeWorkbook(revised: true));

    expect($withoutForms['operation']->counts)->toMatchArray(['texts_updated' => 240, 'rows_created' => 0, 'rows_removed' => 0, 'choices_created' => 0, 'forms_marked' => 0])
        ->and($withoutForms['queries'])->toBeLessThanOrEqual(250)
        ->and($withoutForms['seconds'])->toBeLessThan(10.0)
        ->and($withForms['operation']->counts)->toMatchArray(['texts_updated' => 240, 'forms_synced' => 50, 'forms_marked' => 50])
        ->and($withForms['queries'] - $withoutForms['queries'])->toBeLessThanOrEqual(12)
        ->and($withForms['megabytes'])->toBeLessThan(128.0);
});

it('inspects the large workbook with one query', function () {
    $inspection = null;

    $measurement = measured('InspectTemplateWorkbook', function () use (&$inspection) {
        $inspection = app(InspectTemplateWorkbook::class)->handle(Actor::system('package test'), workbookUpload(largeWorkbook()));
    });

    expect($inspection->importable)->toBeTrue()
        ->and($inspection->summary['questions'])->toBeGreaterThanOrEqual(400)
        ->and($measurement['queries'])->toBe(1)
        ->and($measurement['writes'])->toBe([])
        ->and($measurement['seconds'])->toBeLessThan(3.0);
});
