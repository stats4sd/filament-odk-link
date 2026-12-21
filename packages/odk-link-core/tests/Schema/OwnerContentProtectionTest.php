<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Tests\Support\RawRows;

/*
 * L82 / F36: the foreign key policy of section 2.4 of the C2 implementation design, proved with raw
 * statements so no model, guard or delete action is involved. RESTRICT is the default; the cascades and
 * SET NULLs below are the exhaustive exceptions.
 */

/** MySQL error 1451: cannot delete or update a parent row, a foreign key constraint fails. */
function expectRefusedByForeignKey(string $table, int $id): void
{
    expect(fn () => DB::table($table)->where('id', $id)->delete())->toThrow(
        fn (QueryException $exception) => expect($exception->errorInfo[1])->toBe(1451)
    );

    expect(DB::table($table)->where('id', $id)->exists())->toBeTrue();
}

it('refuses to delete a parent that holds another owner\'s content', function (string $parentTable, string $childTable, string $parentColumn) {
    $ownerId = RawRows::insert('teams');
    $parentId = RawRows::insert($parentTable);
    $childId = RawRows::insert($childTable, [$parentColumn => $parentId, 'owner_id' => $ownerId]);

    expectRefusedByForeignKey($parentTable, $parentId);

    expect(DB::table($childTable)->where('id', $childId)->value('owner_id'))->toBe($ownerId);
})->with([
    'a template with an owner\'s module' => ['odk_templates', 'odk_modules', 'template_id'],
    'a template with an owner\'s choice list' => ['odk_templates', 'odk_choice_lists', 'template_id'],
    'a template with an owner\'s data mapping' => ['odk_templates', 'odk_data_mappings', 'template_id'],
    'a template with an owner\'s form' => ['odk_templates', 'odk_forms', 'template_id'],
    'a module with an owner\'s replacement' => ['odk_modules', 'odk_module_variants', 'module_id'],
    'a choice list with an owner\'s choice' => ['odk_choice_lists', 'odk_choices', 'choice_list_id'],
    'a choice an owner has hidden' => ['odk_choices', 'odk_hidden_choices', 'choice_id'],
    'a data table with an owner\'s variable' => ['odk_data_tables', 'odk_variables', 'data_table_id'],
    'an entity list with an owner\'s entity' => ['odk_entity_lists', 'odk_entities', 'entity_list_id'],
]);

it('refuses to delete a host owner that has any package row, and leaves the row owned', function (string $table) {
    $ownerId = RawRows::insert('teams');
    $rowId = RawRows::insert($table, ['owner_id' => $ownerId]);

    expectRefusedByForeignKey('teams', $ownerId);

    expect(DB::table($table)->where('id', $rowId)->value('owner_id'))->toBe($ownerId);
})->with([
    'odk_templates', 'odk_modules', 'odk_module_variants', 'odk_choice_lists', 'odk_choices', 'odk_hidden_choices',
    'odk_entity_lists', 'odk_owner_languages', 'odk_texts', 'odk_forms', 'odk_projects', 'odk_operations',
    'odk_data_tables', 'odk_data_mappings', 'odk_variables', 'odk_records', 'odk_entities',
]);

it('refuses to delete a form that has submissions', function () {
    $formId = RawRows::insert('odk_forms');
    RawRows::insert('odk_submissions', ['form_id' => $formId]);

    expectRefusedByForeignKey('odk_forms', $formId);
});

it('removes an ownerless child with its parent', function (string $parentTable, string $childTable, string $parentColumn) {
    $parentId = RawRows::insert($parentTable);
    $childId = RawRows::insert($childTable, [$parentColumn => $parentId]);

    DB::table($parentTable)->where('id', $parentId)->delete();

    expect(DB::table($childTable)->where('id', $childId)->exists())->toBeFalse();
})->with([
    'odk_template_revisions.template_id' => ['odk_templates', 'odk_template_revisions', 'template_id'],
    'odk_template_attachments.template_id' => ['odk_templates', 'odk_template_attachments', 'template_id'],
    'odk_survey_rows.module_variant_id' => ['odk_module_variants', 'odk_survey_rows', 'module_variant_id'],
    'odk_form_modules.form_id' => ['odk_forms', 'odk_form_modules', 'form_id'],
    'odk_app_user_forms.app_user_id' => ['odk_app_users', 'odk_app_user_forms', 'app_user_id'],
    'odk_app_user_forms.form_id' => ['odk_forms', 'odk_app_user_forms', 'form_id'],
    'odk_submission_attachments.submission_id' => ['odk_submissions', 'odk_submission_attachments', 'submission_id'],
    'odk_records.submission_id' => ['odk_submissions', 'odk_records', 'submission_id'],
    'odk_records.parent_id' => ['odk_records', 'odk_records', 'parent_id'],
]);

it('keeps the row and empties the reference when the referenced row is deleted', function (string $referencedTable, string $table, string $column) {
    $referencedId = RawRows::insert($referencedTable);
    $rowId = RawRows::insert($table, [$column => $referencedId]);

    DB::table($referencedTable)->where('id', $referencedId)->delete();

    expect(DB::table($table)->where('id', $rowId)->get([$column])->all())->toEqual([(object) [$column => null]]);
})->with([
    'odk_template_revisions.created_by' => ['users', 'odk_template_revisions', 'created_by'],
    'odk_form_builds.requested_by' => ['users', 'odk_form_builds', 'requested_by'],
    'odk_operations.requested_by' => ['users', 'odk_operations', 'requested_by'],
    'odk_operations.parent_id' => ['odk_operations', 'odk_operations', 'parent_id'],
    'odk_entities.submission_id' => ['odk_submissions', 'odk_entities', 'submission_id'],
    'odk_variables.choice_list_id' => ['odk_choice_lists', 'odk_variables', 'choice_list_id'],
]);

it('refuses to delete a template while it points at its current revision', function () {
    $templateId = RawRows::insert('odk_templates');
    $revisionId = RawRows::insert('odk_template_revisions', ['template_id' => $templateId]);
    DB::table('odk_templates')->where('id', $templateId)->update(['current_revision_id' => $revisionId]);

    expectRefusedByForeignKey('odk_templates', $templateId);
});
