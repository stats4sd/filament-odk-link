<?php

/*
 * L63, F15 and section 7.7: a template import gives the same result with one queue worker or with three. An
 * import is one job that fans nothing out, so a second and a third delivery of it find nothing to do.
 *
 * The same replacement (v1, then v2, with a team's form on it) is run twice from an empty database: once by
 * one worker, once with three deliveries of the job arriving at the three moments that differ: while the
 * first worker reads the workbook, while its write is open, and after it has committed. The stored content of
 * the two runs is compared with ids and times left out.
 *
 * It needs real commits: the other workers act on a second connection from inside hooks of the first. No
 * threads, no child processes and no sleeps beyond that connection's one-second lock wait. Every row it
 * commits is deleted afterwards. Three real `queue:work` processes stay a manual release check.
 */

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Stats4sd\OdkLink\Core\Actions\CreateForm;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Jobs\ImportTemplateJob;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\Operations;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\WithoutWrappingTransaction;

uses(WithoutWrappingTransaction::class);

beforeEach(function () {
    openSecondConnection();
    prepareImports();
});

afterEach(fn () => deleteCommittedRows());

/** v1 imported, a team's form with one module left out, and v2 uploaded and waiting for a worker. */
function replacementWaitingForAWorker(): array
{
    Queue::fake();
    $template = Template::factory()->create(['title' => 'Household survey', 'central_form_id' => 'tpl_worker_count']);
    deliverTo(importWorkbook($template, workbookPath('template-v1.xlsx')));

    $form = app(CreateForm::class)->handle(Actor::system('package test'), $template->refresh(), Team::factory()->create(['name' => 'Farmers']));
    $form->formModules()->where('position', 3)->update(['included' => false]);

    $operation = importWorkbook($template, workbookPath('template-v2.xlsx'));

    return [$template, $operation];
}

/** One delivery of the import's job to a worker. */
function deliverTo(Operation $operation): void
{
    ImportTemplateJob::for($operation)->handle(app(Operations::class));
}

/**
 * Everything the import stores, as it would look to someone who cannot see ids or clocks: every content
 * table, each row under its natural key, parents named instead of numbered, times reduced to set or not set.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function normalisedContent(): array
{
    $strip = function (object $row): array {
        $row = (array) $row;

        foreach ($row as $column => $value) {
            if ($column === 'id' || str_ends_with($column, '_id') || in_array($column, ['created_at', 'updated_at'], true)) {
                unset($row[$column]);
            } elseif (str_ends_with($column, '_at') || $column === 'stale_since') {
                $row[$column] = $value !== null;
            }
        }

        return $row;
    };
    $rows = fn ($query): array => $query->get()->map($strip)->all();
    $items = "case x.item_type when 'odk_survey_row' then (select concat('row:', r.name) from odk_survey_rows r where r.id = x.item_id)"
        . " else (select concat('choice:', l.list_name, '/', c.name, '/', c.filter_key) from odk_choices c join odk_choice_lists l on l.id = c.choice_list_id where c.id = x.item_id) end";

    return [
        'templates' => $rows(DB::table('odk_templates as t')->leftJoin('odk_languages as g', 'g.id', '=', 't.default_language_id')->leftJoin('odk_template_revisions as v', 'v.id', '=', 't.current_revision_id')
            ->orderBy('t.title')->select('t.*', 'g.tag as default_language', 'v.number as current_revision')),
        'revisions' => $rows(DB::table('odk_template_revisions')->orderBy('number')),
        'modules' => $rows(DB::table('odk_modules')->orderBy('key')),
        'variants' => $rows(DB::table('odk_module_variants as x')->join('odk_modules as m', 'm.id', '=', 'x.module_id')->orderBy('m.key')->select('x.*', 'm.key as module')),
        'rows' => $rows(DB::table('odk_survey_rows as x')->join('odk_module_variants as v', 'v.id', '=', 'x.module_variant_id')->join('odk_modules as m', 'm.id', '=', 'v.module_id')
            ->leftJoin('odk_choice_lists as l', 'l.id', '=', 'x.choice_list_id')->orderBy('x.name')->select('x.*', 'm.key as module', 'l.list_name as list')),
        'lists' => $rows(DB::table('odk_choice_lists')->orderBy('list_name')),
        'choices' => $rows(DB::table('odk_choices as x')->join('odk_choice_lists as l', 'l.id', '=', 'x.choice_list_id')
            ->orderBy('l.list_name')->orderBy('x.name')->orderBy('x.filter_key')->select('x.*', 'l.list_name as list')),
        'texts' => $rows(DB::table('odk_texts as x')->join('odk_languages as g', 'g.id', '=', 'x.language_id')
            ->selectRaw("x.*, g.tag as language, {$items} as item")->orderBy('item')->orderBy('x.field')->orderBy('g.tag')),
        'attachments' => $rows(DB::table('odk_template_attachments as x')->leftJoin('odk_choice_lists as l', 'l.id', '=', 'x.choice_list_id')->orderBy('x.name')->select('x.*', 'l.list_name as list')),
        'tables' => $rows(DB::table('odk_data_tables')->orderBy('name')),
        'mappings' => $rows(DB::table('odk_data_mappings as x')->join('odk_data_tables as d', 'd.id', '=', 'x.data_table_id')->orderBy('x.path')->select('x.*', 'd.name as table')),
        'variables' => $rows(DB::table('odk_variables as x')->join('odk_data_tables as d', 'd.id', '=', 'x.data_table_id')->leftJoin('odk_choice_lists as l', 'l.id', '=', 'x.choice_list_id')
            ->orderBy('d.name')->orderBy('x.name')->select('x.*', 'd.name as table', 'l.list_name as list')),
        'forms' => $rows(DB::table('odk_forms as x')->join('teams as o', 'o.id', '=', 'x.owner_id')->orderBy('o.name')->select('x.*', 'o.name as owner')),
        'selections' => array_values(ownerSelections()),
        'operations' => $rows(DB::table('odk_operations')->orderBy('id')->select('type', 'status', 'step', 'attempts', 'counts', 'failure_code')),
    ];
}

it('stores the same content whether one worker or three receive the import', function () {
    // One worker.
    [, $operation] = replacementWaitingForAWorker();
    deliverTo($operation);
    $oneWorker = normalisedContent();

    deleteCommittedRows();
    openSecondConnection();
    prepareImports();

    // Three deliveries of the same job.
    [$template, $operation] = replacementWaitingForAWorker();
    $outcomes = [];
    $contentQueries = [];
    $contentTables = implode('|', array_diff(IMPORT_CONTENT_TABLES, ['odk_templates']));

    $asAnotherWorker = function (string $when) use ($template, $operation, &$outcomes, &$contentQueries, $contentTables) {
        $listener = function (QueryExecuted $query) use ($when, &$contentQueries, $contentTables) {
            if ($query->connectionName === IMPORT_SECOND_CONNECTION && preg_match("/`(?:{$contentTables})`/", $query->sql) === 1) {
                $contentQueries[$when][] = $query->sql;
            }
        };
        DB::listen($listener);

        onSecondConnection($template, function () use ($when, $operation, &$outcomes) {
            try {
                deliverTo(Operation::query()->findOrFail($operation->id));
                $outcomes[$when] = Operation::query()->findOrFail($operation->id)->only(['status', 'attempts']);
            } catch (QueryException $exception) {
                $outcomes[$when] = $exception->errorInfo[1];
            }
        });
    };

    spyOnWorkbookLoader(fn () => $asAnotherWorker('while the first reads'));
    pauseAfterWriting(fn () => $asAnotherWorker('while its write is open'));

    deliverTo($operation);
    $asAnotherWorker('after it committed');

    // The second worker finds the run taken and leaves. The third meets the row the open write holds: here it
    // gives up after its second; a real worker waits for the commit and then finds the run finished, as the
    // last delivery does. None of them reads or writes a content table.
    expect($outcomes)->toBe([
        'while the first reads' => ['status' => OperationStatus::Running, 'attempts' => 1],
        'while its write is open' => 1205,
        'after it committed' => ['status' => OperationStatus::Succeeded, 'attempts' => 1],
    ])
        ->and($contentQueries)->toBe([])
        ->and(Operation::query()->where('type', 'template_import')->count())->toBe(2);

    $threeWorkers = normalisedContent();

    expect($threeWorkers)->toEqual($oneWorker)
        ->and($threeWorkers['selections'])->toBe([['household', 'assets', 'crops', '!livelihoods', 'closing']])
        ->and(array_map(count(...), $threeWorkers))->toMatchArray(['templates' => 1, 'revisions' => 2, 'modules' => 5, 'rows' => 26, 'forms' => 1, 'operations' => 2])
        ->and($threeWorkers['forms'][0])->toMatchArray(['owner' => 'Farmers', 'stale_since' => true, 'stale_reason' => 'template_import']);
});
