<?php

/*
 * C6 design, sections 3.1 and 3.8, with real commits on two connections: what a build reads once its locks
 * are held, and how two forms that build at once converge on one shared variable.
 *
 * The suite's wrapping transaction is off here, so each test deletes what it committed.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Actions\SetDataMapping;
use Stats4sd\OdkLink\Core\Forms\Build\FormBuilder;
use Stats4sd\OdkLink\Core\Models\DataTable;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Variable;
use Stats4sd\OdkLink\Core\Tests\Support\WithoutWrappingTransaction;

uses(WithoutWrappingTransaction::class);

beforeEach(function () {
    prepareImports();
    openSecondConnection();
});

afterEach(fn () => deleteCommittedRows());

it('refuses to take a snapshot outside a transaction', function () {
    [$form] = buildableForm();

    expect(fn () => app(FormBuilder::class)->snapshot($form, null))->toThrow(LogicException::class, 'only inside a database transaction');
});

it('gives two forms that build at once the one shared variable, and freezes its id in both', function () {
    [$form, $template] = buildableForm();
    $other = formOf($template);
    $table = DataTable::factory()->create();
    app(SetDataMapping::class)->handle(asSystem(), $template, '/asset_rep', $table);

    // The second build has begun and has read: its view of the database is from before the first commits.
    $later = DB::connection(IMPORT_SECOND_CONNECTION);
    $later->beginTransaction();
    $seenBefore = $later->table('odk_variables')->where('data_table_id', $table->id)->count();

    DB::transaction(fn () => app(FormBuilder::class)->snapshot($form, null));

    DB::setDefaultConnection(IMPORT_SECOND_CONNECTION);

    try {
        $seenAfter = $later->table('odk_variables')->where('data_table_id', $table->id)->count();
        $second = app(FormBuilder::class)->snapshot(Form::query()->findOrFail($other->id), null);
        $later->commit();
    } finally {
        DB::setDefaultConnection(test()->firstConnection);
    }

    $variables = Variable::query()->where('data_table_id', $table->id)->orderBy('id')->pluck('id', 'name')->all();
    $frozen = fn (int $formId): array => array_column(
        collect(DB::table('odk_form_builds')->where('form_id', $formId)->get()->map(fn ($build) => json_decode($build->mapping, true))->sole())->firstWhere('path', '/asset_rep')['variables'],
        'variable_id',
        'name',
    );

    // The plain read of the second transaction never saw the first one's variables.
    expect([$seenBefore, $seenAfter])->toBe([0, 0])
        ->and(array_keys($variables))->toBe(['asset_name', 'asset_count'])
        ->and($frozen($form->id))->toBe($variables)
        ->and($frozen($other->id))->toBe($variables)
        ->and($second->build->mapping_hash)->toBe(DB::table('odk_form_builds')->where('form_id', $form->id)->value('mapping_hash'));
});
