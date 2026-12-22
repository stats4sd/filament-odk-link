<?php

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Tests\Support\RawRows;

/*
 * L82: the natural keys hold in the database itself. NULLs are distinct in a MySQL unique key, so the keys
 * use the generated `owner_key` (0 for a shared row) and never a nullable column. Rows are inserted through
 * the query builder because no model may get in the way of what is being proved.
 */

dataset('shared-or-owned natural keys', [
    'odk_modules' => ['odk_modules', fn () => ['template_id' => RawRows::insert('odk_templates'), 'key' => 'household']],
    'odk_module_variants' => ['odk_module_variants', fn () => ['module_id' => RawRows::insert('odk_modules')]],
    'odk_choice_lists' => ['odk_choice_lists', fn () => ['template_id' => RawRows::insert('odk_templates'), 'list_name' => 'yes_no']],
    'odk_choices' => ['odk_choices', fn () => ['choice_list_id' => RawRows::insert('odk_choice_lists'), 'name' => 'yes', 'filter_key' => 'kenya']],
    'odk_texts' => ['odk_texts', fn () => ['item_type' => 'odk_choice', 'item_id' => 7, 'field' => 'label', 'language_id' => RawRows::insert('odk_languages')]],
    'odk_projects' => ['odk_projects', fn () => ['owner_id' => null]],
    'odk_data_tables' => ['odk_data_tables', fn () => ['name' => 'households']],
    'odk_data_mappings' => ['odk_data_mappings', fn () => ['template_id' => RawRows::insert('odk_templates'), 'path' => '/household/members']],
    'odk_variables' => ['odk_variables', fn () => ['data_table_id' => RawRows::insert('odk_data_tables'), 'name' => 'age']],
    'odk_entity_lists' => ['odk_entity_lists', fn () => ['name' => 'farms']],
]);

it('generates owner key 0 for a shared row and the owner id for an owned row', function () {
    $ownerId = RawRows::insert('teams');

    $sharedTemplateId = RawRows::insert('odk_templates');
    $ownedTemplateId = RawRows::insert('odk_templates', ['owner_id' => $ownerId]);

    expect(DB::table('odk_templates')->where('id', $sharedTemplateId)->value('owner_key'))->toBe(0)
        ->and(DB::table('odk_templates')->where('id', $ownedTemplateId)->value('owner_key'))->toBe($ownerId);
});

it('refuses a second shared row with the same natural key', function (string $table, Closure $naturalKey) {
    $sharedRow = ['owner_id' => null, ...$naturalKey()];
    RawRows::insert($table, $sharedRow);

    expect(fn () => RawRows::insert($table, $sharedRow))->toThrow(UniqueConstraintViolationException::class);
})->with('shared-or-owned natural keys');

it('refuses a second row of one owner with the same natural key', function (string $table, Closure $naturalKey) {
    $ownedRow = [...$naturalKey(), 'owner_id' => RawRows::insert('teams')];
    RawRows::insert($table, $ownedRow);

    expect(fn () => RawRows::insert($table, $ownedRow))->toThrow(UniqueConstraintViolationException::class);
})->with('shared-or-owned natural keys');

it('lets a shared row and the rows of two owners share a natural key', function (string $table, Closure $naturalKey) {
    $key = $naturalKey();

    $ids = [
        RawRows::insert($table, [...$key, 'owner_id' => null]),
        RawRows::insert($table, [...$key, 'owner_id' => RawRows::insert('teams')]),
        RawRows::insert($table, [...$key, 'owner_id' => RawRows::insert('teams')]),
    ];

    expect(DB::table($table)->whereIn('id', $ids)->count())->toBe(3);
})->with('shared-or-owned natural keys');

it('refuses the same choice twice when neither has a filter key', function () {
    $choice = ['choice_list_id' => RawRows::insert('odk_choice_lists'), 'name' => 'maize'];
    $firstId = RawRows::insert('odk_choices', $choice);

    expect(fn () => RawRows::insert('odk_choices', $choice))->toThrow(UniqueConstraintViolationException::class)
        ->and(DB::table('odk_choices')->where('id', $firstId)->value('filter_key'))->toBe('');
});

it('lets one choice name repeat under different filter keys', function () {
    $listId = RawRows::insert('odk_choice_lists');

    RawRows::insert('odk_choices', ['choice_list_id' => $listId, 'name' => 'central', 'filter_key' => 'kenya']);
    RawRows::insert('odk_choices', ['choice_list_id' => $listId, 'name' => 'central', 'filter_key' => 'uganda']);

    expect(DB::table('odk_choices')->where('choice_list_id', $listId)->count())->toBe(2);
});

it('treats identifiers that differ only in case as different', function () {
    $listId = RawRows::insert('odk_choice_lists');

    RawRows::insert('odk_choices', ['choice_list_id' => $listId, 'name' => 'Yes']);
    RawRows::insert('odk_choices', ['choice_list_id' => $listId, 'name' => 'yes']);

    expect(DB::table('odk_choices')->where('choice_list_id', $listId)->where('name', 'yes')->count())->toBe(1);
});

it('treats language tags that differ only in case as the same language', function () {
    RawRows::insert('odk_languages', ['tag' => 'fr-SN']);

    expect(fn () => RawRows::insert('odk_languages', ['tag' => 'fr-sn']))->toThrow(UniqueConstraintViolationException::class);
});

it('allows one form per owner per template', function () {
    $templateId = RawRows::insert('odk_templates');
    $ownerId = RawRows::insert('teams');
    RawRows::insert('odk_forms', ['template_id' => $templateId, 'owner_id' => $ownerId]);

    expect(fn () => RawRows::insert('odk_forms', ['template_id' => $templateId, 'owner_id' => $ownerId]))
        ->toThrow(UniqueConstraintViolationException::class);

    RawRows::insert('odk_forms', ['template_id' => $templateId, 'owner_id' => RawRows::insert('teams')]);
    RawRows::insert('odk_forms', ['template_id' => RawRows::insert('odk_templates'), 'owner_id' => $ownerId]);

    expect(DB::table('odk_forms')->where('template_id', $templateId)->orWhere('owner_id', $ownerId)->count())->toBe(3);
});

it('keeps same-named choice lists of two templates as two rows and refuses the name twice in one template', function () {
    $firstTemplateId = RawRows::insert('odk_templates');
    $secondTemplateId = RawRows::insert('odk_templates');

    $firstListId = RawRows::insert('odk_choice_lists', ['template_id' => $firstTemplateId, 'list_name' => 'yes_no']);
    $secondListId = RawRows::insert('odk_choice_lists', ['template_id' => $secondTemplateId, 'list_name' => 'yes_no']);

    expect($secondListId)->not->toBe($firstListId)
        ->and(fn () => RawRows::insert('odk_choice_lists', ['template_id' => $firstTemplateId, 'list_name' => 'yes_no']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('allows one live shared credential per project and any number of revoked or enumerator ones', function () {
    $projectId = RawRows::insert('odk_projects');
    $revokedId = RawRows::insert('odk_app_users', ['project_id' => $projectId, 'scope' => 'owner', 'revoked_at' => '2026-12-20 12:00:00']);
    $liveId = RawRows::insert('odk_app_users', ['project_id' => $projectId, 'scope' => 'owner']);
    RawRows::insert('odk_app_users', ['project_id' => $projectId, 'scope' => 'owner', 'revoked_at' => '2026-12-21 12:00:00']);
    RawRows::insert('odk_app_users', ['project_id' => $projectId, 'scope' => 'enumerator']);
    RawRows::insert('odk_app_users', ['project_id' => $projectId, 'scope' => 'enumerator']);

    expect(fn () => RawRows::insert('odk_app_users', ['project_id' => $projectId, 'scope' => 'owner']))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and(DB::table('odk_app_users')->where('id', $liveId)->value('shared_key'))->toBe($projectId)
        ->and(DB::table('odk_app_users')->where('id', $revokedId)->value('shared_key'))->toBeNull();
});
