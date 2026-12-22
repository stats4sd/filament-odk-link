<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Tests\Support\RawRows;

/*
 * F39 / L53: the schema is what section 2 of the C2 implementation design says it is. The contract below is
 * written from that document, not from the migrations, so a migration that drifts fails here.
 *
 * Column notation: `<type>[ bin][ null][ default:<value>]`. `bin` is the utf8mb4_bin collation. Every table
 * also has `id` and nullable `created_at` / `updated_at`, asserted once for all. Unique keys and foreign
 * keys are exhaustive. `index` lists the declared indexes; MySQL adds its own for foreign keys.
 */

const OWNER_KEY_EXPRESSION = '`owner_key` bigint unsigned GENERATED ALWAYS AS (coalesce(`owner_id`,0)) STORED NOT NULL';

function schemaContract(): array
{
    $sharedOrOwned = ['owner_id' => 'bigint unsigned null', 'owner_key' => 'bigint unsigned'];
    $ownerKey = ['owner_key' => OWNER_KEY_EXPRESSION];

    return [
        'odk_languages' => [
            'columns' => ['tag' => 'varchar(35)', 'name' => 'varchar(255)'],
            'unique' => ['tag'],
            'index' => [],
            'foreign' => [],
        ],
        'odk_templates' => [
            'columns' => [
                ...$sharedOrOwned,
                'title' => 'varchar(255)',
                'settings' => 'json',
                'default_language_id' => 'bigint unsigned null',
                'central_form_id' => 'varchar(64) bin',
                'withdrawn_at' => 'datetime null',
                'current_revision_id' => 'bigint unsigned null',
            ],
            'unique' => ['central_form_id'],
            'index' => ['owner_key'],
            'foreign' => [
                'owner_id' => 'teams restrict',
                'default_language_id' => 'odk_languages restrict',
                'current_revision_id' => 'odk_template_revisions restrict',
            ],
            'generated' => $ownerKey,
        ],
        'odk_template_revisions' => [
            'columns' => [
                'template_id' => 'bigint unsigned',
                'number' => 'int unsigned',
                'checksum' => 'char(64)',
                'original_filename' => 'varchar(255)',
                'created_by' => 'bigint unsigned null',
                'imported_at' => 'datetime null',
            ],
            'unique' => ['template_id,number'],
            'index' => ['template_id,checksum'],
            'foreign' => ['template_id' => 'odk_templates cascade', 'created_by' => 'users set null'],
        ],
        'odk_modules' => [
            'columns' => [
                'template_id' => 'bigint unsigned',
                ...$sharedOrOwned,
                'key' => 'varchar(100) bin',
                'label' => 'varchar(255)',
                'position' => 'int unsigned default:0',
                'is_optional' => 'tinyint(1) default:0',
                'is_replaceable' => 'tinyint(1) default:0',
                'retired_at' => 'datetime null',
            ],
            'unique' => ['template_id,owner_key,key'],
            'index' => ['template_id,position'],
            'foreign' => ['template_id' => 'odk_templates restrict', 'owner_id' => 'teams restrict'],
            'generated' => $ownerKey,
        ],
        'odk_module_variants' => [
            'columns' => [
                'module_id' => 'bigint unsigned',
                ...$sharedOrOwned,
                'managed_by' => 'varchar(8) null',
                'content_hash' => 'char(64) null',
                'base_content_hash' => 'char(64) null',
            ],
            'unique' => ['module_id,owner_key'],
            'index' => [],
            'foreign' => ['module_id' => 'odk_modules restrict', 'owner_id' => 'teams restrict'],
            'generated' => $ownerKey,
        ],
        'odk_survey_rows' => [
            'columns' => [
                'module_variant_id' => 'bigint unsigned',
                'name' => 'varchar(255) bin',
                'type' => 'varchar(255)',
                'position' => 'int unsigned',
                'path' => 'varchar(500) bin default:',
                'choice_list_id' => 'bigint unsigned null',
                'attachment_name' => 'varchar(255) bin null',
                'relevant' => 'text null',
                'constraint' => 'text null',
                'calculation' => 'text null',
                'required' => 'text null',
                'read_only' => 'text null',
                'default' => 'text null',
                'repeat_count' => 'text null',
                'appearance' => 'text null',
                'parameters' => 'text null',
                'choice_filter' => 'text null',
                'trigger' => 'text null',
                'extra' => 'json',
                'retired_at' => 'datetime null',
            ],
            'unique' => ['module_variant_id,name'],
            'index' => ['module_variant_id,position', 'choice_list_id'],
            'foreign' => ['module_variant_id' => 'odk_module_variants cascade', 'choice_list_id' => 'odk_choice_lists restrict'],
        ],
        'odk_template_attachments' => [
            'columns' => [
                'template_id' => 'bigint unsigned',
                'name' => 'varchar(255) bin',
                'source' => 'varchar(16)',
                'choice_list_id' => 'bigint unsigned null',
                'entity_list_name' => 'varchar(255) bin null',
            ],
            'unique' => ['template_id,name'],
            'index' => [],
            'foreign' => ['template_id' => 'odk_templates cascade', 'choice_list_id' => 'odk_choice_lists restrict'],
        ],
        'odk_choice_lists' => [
            'columns' => [
                'template_id' => 'bigint unsigned',
                ...$sharedOrOwned,
                'list_name' => 'varchar(255) bin',
                'owners_may_add' => 'tinyint(1) default:0',
                'owners_may_hide' => 'tinyint(1) default:0',
                'extra_fields' => 'json',
                'retired_at' => 'datetime null',
            ],
            'unique' => ['template_id,owner_key,list_name'],
            'index' => [],
            'foreign' => ['template_id' => 'odk_templates restrict', 'owner_id' => 'teams restrict'],
            'generated' => $ownerKey,
        ],
        'odk_choices' => [
            'columns' => [
                'choice_list_id' => 'bigint unsigned',
                ...$sharedOrOwned,
                'name' => 'varchar(255) bin',
                'filter_key' => 'varchar(255) bin default:',
                'position' => 'int unsigned default:0',
                'extra' => 'json',
                'retired_at' => 'datetime null',
            ],
            'unique' => ['choice_list_id,owner_key,name,filter_key'],
            'index' => ['choice_list_id,position'],
            'foreign' => ['choice_list_id' => 'odk_choice_lists restrict', 'owner_id' => 'teams restrict'],
            'generated' => $ownerKey,
        ],
        'odk_hidden_choices' => [
            'columns' => ['owner_id' => 'bigint unsigned', 'choice_id' => 'bigint unsigned'],
            'unique' => ['owner_id,choice_id'],
            'index' => ['choice_id'],
            'foreign' => ['owner_id' => 'teams restrict', 'choice_id' => 'odk_choices restrict'],
        ],
        'odk_owner_languages' => [
            'columns' => ['owner_id' => 'bigint unsigned', 'language_id' => 'bigint unsigned', 'position' => 'int unsigned default:0'],
            'unique' => ['owner_id,language_id'],
            'index' => ['owner_id,position'],
            'foreign' => ['owner_id' => 'teams restrict', 'language_id' => 'odk_languages restrict'],
        ],
        'odk_texts' => [
            'columns' => [
                'item_type' => 'varchar(32)',
                'item_id' => 'bigint unsigned',
                'field' => 'varchar(32)',
                'language_id' => 'bigint unsigned',
                ...$sharedOrOwned,
                'text' => 'text',
                'source_hash' => 'char(64) null',
            ],
            'unique' => ['item_type,item_id,field,language_id,owner_key'],
            'index' => ['owner_id', 'language_id'],
            'foreign' => ['language_id' => 'odk_languages restrict', 'owner_id' => 'teams restrict'],
            'generated' => $ownerKey,
        ],
        'odk_forms' => [
            'columns' => [
                'template_id' => 'bigint unsigned',
                'owner_id' => 'bigint unsigned',
                'title' => 'varchar(255)',
                'central_form_id' => 'varchar(64) bin',
                'stale_since' => 'datetime null',
                'stale_reason' => 'varchar(64) null',
                'last_polled_at' => 'datetime null',
                'closed_at' => 'datetime null',
                'draft_build_id' => 'bigint unsigned null',
                'published_build_id' => 'bigint unsigned null',
            ],
            'unique' => ['template_id,owner_id', 'owner_id,central_form_id'],
            'index' => [],
            'foreign' => [
                'template_id' => 'odk_templates restrict',
                'owner_id' => 'teams restrict',
                'draft_build_id' => 'odk_form_builds restrict',
                'published_build_id' => 'odk_form_builds restrict',
            ],
        ],
        'odk_form_modules' => [
            'columns' => [
                'form_id' => 'bigint unsigned',
                'module_id' => 'bigint unsigned',
                'included' => 'tinyint(1) default:1',
                'position' => 'int unsigned default:0',
            ],
            'unique' => ['form_id,module_id'],
            'index' => ['form_id,position'],
            'foreign' => ['form_id' => 'odk_forms cascade', 'module_id' => 'odk_modules restrict'],
        ],
        'odk_form_builds' => [
            'columns' => [
                'form_id' => 'bigint unsigned',
                'number' => 'int unsigned',
                'central_version' => 'varchar(64) bin',
                'template_revision_id' => 'bigint unsigned',
                'requested_by' => 'bigint unsigned null',
                'input_hash' => 'char(64)',
                'mapping_hash' => 'char(64)',
                'manifest' => 'json',
                'mapping' => 'json',
                'schema' => 'json null',
                'step' => 'varchar(32) default:built',
                'progress' => 'json',
                'deployed_at' => 'datetime null',
                'published_at' => 'datetime null',
            ],
            'unique' => ['form_id,number', 'form_id,central_version'],
            'index' => ['form_id,input_hash', 'template_revision_id'],
            'foreign' => [
                'form_id' => 'odk_forms restrict',
                'template_revision_id' => 'odk_template_revisions restrict',
                'requested_by' => 'users set null',
            ],
        ],
        'odk_projects' => [
            'columns' => [
                ...$sharedOrOwned,
                'central_project_id' => 'int unsigned null',
                'name' => 'varchar(255)',
                'archived_at' => 'datetime null',
            ],
            'unique' => ['owner_key', 'central_project_id'],
            'index' => [],
            'foreign' => ['owner_id' => 'teams restrict'],
            'generated' => $ownerKey,
        ],
        'odk_app_users' => [
            'columns' => [
                'project_id' => 'bigint unsigned',
                'display_name' => 'varchar(255)',
                'scope' => 'varchar(16)',
                'central_id' => 'int unsigned null',
                'token' => 'text null',
                'revoked_at' => 'datetime null',
                'shared_key' => 'bigint unsigned null',
            ],
            'unique' => ['shared_key'],
            'index' => ['project_id'],
            'foreign' => ['project_id' => 'odk_projects restrict'],
            'generated' => [
                'shared_key' => "`shared_key` bigint unsigned GENERATED ALWAYS AS (if(((`scope` = _utf8mb4'owner') and (`revoked_at` is null)),`project_id`,NULL)) STORED,",
            ],
        ],
        'odk_app_user_forms' => [
            'columns' => ['app_user_id' => 'bigint unsigned', 'form_id' => 'bigint unsigned', 'central_assigned_at' => 'datetime null'],
            'unique' => ['app_user_id,form_id'],
            'index' => ['form_id'],
            'foreign' => ['app_user_id' => 'odk_app_users cascade', 'form_id' => 'odk_forms cascade'],
        ],
        'odk_operations' => [
            'columns' => [
                'subject_type' => 'varchar(32)',
                'subject_id' => 'bigint unsigned',
                'owner_id' => 'bigint unsigned null',
                'parent_id' => 'bigint unsigned null',
                'type' => 'varchar(32)',
                'lock_kind' => 'varchar(32)',
                'active_lock' => 'varchar(32) null',
                'status' => 'varchar(16)',
                'step' => 'varchar(64) null',
                'attempts' => 'smallint unsigned default:0',
                'lock_version' => 'int unsigned default:0',
                'counts' => 'json',
                'errors' => 'json',
                'context' => 'json',
                'failure_code' => 'varchar(64) null',
                'cause_key' => 'varchar(191) null',
                'requested_by' => 'bigint unsigned null',
                'queued_at' => 'datetime',
                'started_at' => 'datetime null',
                'heartbeat_at' => 'datetime null',
                'expires_at' => 'datetime',
                'finished_at' => 'datetime null',
                'notified_at' => 'datetime null',
            ],
            'unique' => ['subject_type,subject_id,active_lock'],
            'index' => ['subject_type,subject_id,id', 'owner_id,id', 'status,expires_at', 'cause_key,notified_at', 'parent_id'],
            'foreign' => ['owner_id' => 'teams restrict', 'parent_id' => 'odk_operations set null', 'requested_by' => 'users set null'],
        ],
        'odk_submissions' => [
            'columns' => [
                'form_id' => 'bigint unsigned',
                'form_build_id' => 'bigint unsigned null',
                'central_id' => 'varchar(255) bin',
                'current_instance_id' => 'varchar(255) bin',
                'central_version' => 'varchar(64) bin',
                'review_state' => 'varchar(16) null',
                'submitter_id' => 'int unsigned null',
                'submitter_name' => 'varchar(255) null',
                'device_id' => 'varchar(255) null',
                'submitted_at' => 'datetime(3)',
                'central_updated_at' => 'datetime(3) null',
                'edit_count' => 'int unsigned default:0',
                'attachments_expected' => 'int unsigned default:0',
                'attachments_present' => 'int unsigned default:0',
                'revision' => 'int unsigned default:1',
                'records_revision' => 'int unsigned null',
                'host_revision' => 'int unsigned null',
                'content' => 'json',
            ],
            'unique' => ['form_id,central_id'],
            'index' => ['form_id,submitted_at', 'form_build_id', 'form_id,review_state'],
            'foreign' => ['form_id' => 'odk_forms restrict', 'form_build_id' => 'odk_form_builds restrict'],
        ],
        'odk_submission_attachments' => [
            'columns' => ['submission_id' => 'bigint unsigned', 'name' => 'varchar(255) bin', 'fetched_at' => 'datetime null'],
            'unique' => ['submission_id,name'],
            'index' => [],
            'foreign' => ['submission_id' => 'odk_submissions cascade'],
        ],
        'odk_data_tables' => [
            'columns' => [
                ...$sharedOrOwned,
                'name' => 'varchar(255) bin',
                'label' => 'varchar(255)',
                'key_variable' => 'varchar(255) bin null',
            ],
            'unique' => ['owner_key,name'],
            'index' => [],
            'foreign' => ['owner_id' => 'teams restrict'],
            'generated' => $ownerKey,
        ],
        'odk_data_mappings' => [
            'columns' => [
                'template_id' => 'bigint unsigned',
                ...$sharedOrOwned,
                'path' => 'varchar(500) bin default:',
                'data_table_id' => 'bigint unsigned',
                'is_override' => 'tinyint(1) default:0',
            ],
            'unique' => ['template_id,owner_key,path'],
            'index' => ['data_table_id'],
            'foreign' => ['template_id' => 'odk_templates restrict', 'owner_id' => 'teams restrict', 'data_table_id' => 'odk_data_tables restrict'],
            'generated' => $ownerKey,
        ],
        'odk_variables' => [
            'columns' => [
                'data_table_id' => 'bigint unsigned',
                ...$sharedOrOwned,
                'name' => 'varchar(255) bin',
                'label' => 'varchar(500) null',
                'type' => 'varchar(64)',
                'position' => 'int unsigned default:0',
                'choice_list_id' => 'bigint unsigned null',
                'retired_at' => 'datetime null',
            ],
            'unique' => ['data_table_id,owner_key,name'],
            'index' => ['data_table_id,position'],
            'foreign' => ['data_table_id' => 'odk_data_tables restrict', 'owner_id' => 'teams restrict', 'choice_list_id' => 'odk_choice_lists set null'],
            'generated' => $ownerKey,
        ],
        'odk_records' => [
            'columns' => [
                'submission_id' => 'bigint unsigned',
                'source_path' => 'varchar(500) bin default:',
                'owner_id' => 'bigint unsigned',
                'data_table_id' => 'bigint unsigned',
                'parent_id' => 'bigint unsigned null',
                'submission_revision' => 'int unsigned',
                'values' => 'json',
            ],
            'unique' => ['submission_id,source_path'],
            'index' => ['data_table_id,owner_id,id', 'parent_id'],
            'foreign' => [
                'submission_id' => 'odk_submissions cascade',
                'owner_id' => 'teams restrict',
                'data_table_id' => 'odk_data_tables restrict',
                'parent_id' => 'odk_records cascade',
            ],
        ],
        'odk_entity_lists' => [
            'columns' => [
                ...$sharedOrOwned,
                'name' => 'varchar(255) bin',
                'properties' => 'json',
                'delivery' => 'varchar(16) default:csv',
                'last_synced_at' => 'datetime null',
            ],
            'unique' => ['owner_key,name'],
            'index' => [],
            'foreign' => ['owner_id' => 'teams restrict'],
            'generated' => $ownerKey,
        ],
        'odk_entities' => [
            'columns' => [
                'entity_list_id' => 'bigint unsigned',
                'owner_id' => 'bigint unsigned null',
                'uuid' => 'char(36)',
                'label' => 'varchar(500)',
                'properties' => 'json',
                'origin' => 'varchar(16) default:platform',
                'submission_id' => 'bigint unsigned null',
                'central_version' => 'int unsigned null',
                'pushed_at' => 'datetime null',
                'deleted_at' => 'datetime null',
            ],
            'unique' => ['entity_list_id,uuid'],
            'index' => ['entity_list_id,owner_id', 'submission_id'],
            'foreign' => ['entity_list_id' => 'odk_entity_lists restrict', 'owner_id' => 'teams restrict', 'submission_id' => 'odk_submissions set null'],
        ],
    ];
}

function describeColumn(array $column): string
{
    return $column['type']
        . ($column['collation'] === 'utf8mb4_bin' ? ' bin' : '')
        . ($column['nullable'] ? ' null' : '')
        . ($column['default'] === null ? '' : " default:{$column['default']}");
}

function createTableStatement(string $table): string
{
    return DB::selectOne("SHOW CREATE TABLE `{$table}`")->{'Create Table'};
}

it('has exactly the 27 package tables', function () {
    expect(array_keys(schemaContract()))->toEqualCanonicalizing(odkTables())
        ->and(existingOdkTables())->toEqualCanonicalizing(odkTables());
});

it('gives each table the specified columns', function (string $table) {
    $expectedColumns = [
        'id' => 'bigint unsigned',
        ...schemaContract()[$table]['columns'],
        'created_at' => 'timestamp null',
        'updated_at' => 'timestamp null',
    ];

    $columns = collect(Schema::getColumns($table))->mapWithKeys(fn (array $column) => [$column['name'] => describeColumn($column)]);

    expect($columns->all())->toEqual($expectedColumns);
})->with(fn () => odkTables());

it('stores each table in InnoDB as utf8mb4', function (string $table) {
    expect(createTableStatement($table))->toMatch('/\) ENGINE=InnoDB( AUTO_INCREMENT=\d+)? DEFAULT CHARSET=utf8mb4 /');
})->with(fn () => odkTables());

it('gives each table the specified unique keys and indexes', function (string $table) {
    $indexes = collect(Schema::getIndexes($table))->reject(fn (array $index) => $index['primary']);
    $columnLists = fn (bool $unique) => $indexes
        ->where('unique', $unique)
        ->map(fn (array $index) => implode(',', $index['columns']))
        ->values()
        ->all();

    expect($columnLists(true))->toEqualCanonicalizing(schemaContract()[$table]['unique'])
        ->and($columnLists(false))->toContain(...schemaContract()[$table]['index']);
})->with(fn () => odkTables());

it('gives each table the specified foreign keys and delete rules', function (string $table) {
    $foreignKeys = collect(Schema::getForeignKeys($table))->mapWithKeys(fn (array $foreignKey) => [
        implode(',', $foreignKey['columns']) => "{$foreignKey['foreign_table']} {$foreignKey['on_delete']}",
    ]);

    expect($foreignKeys->all())->toEqual(schemaContract()[$table]['foreign'])
        ->and(collect(Schema::getForeignKeys($table))->pluck('on_update')->unique()->values()->all())->toBeIn([[], ['no action']]);
})->with(fn () => odkTables());

it('stores each generated column with the specified expression', function (string $table, string $column, string $definition) {
    $generation = collect(Schema::getColumns($table))->firstWhere('name', $column)['generation'];

    expect($generation['type'])->toBe('stored')
        ->and(createTableStatement($table))->toContain($definition);
})->with(function () {
    foreach (schemaContract() as $table => $contract) {
        foreach ($contract['generated'] ?? [] as $column => $definition) {
            yield "{$table}.{$column}" => [$table, $column, $definition];
        }
    }
});

it('has no generated column outside the contract', function () {
    $generatedColumns = collect(odkTables())->flatMap(fn (string $table) => collect(Schema::getColumns($table))
        ->filter(fn (array $column) => $column['generation'] !== null)
        ->map(fn (array $column) => "{$table}.{$column['name']}"));

    $expected = collect(schemaContract())->flatMap(fn (array $contract, string $table) => collect(array_keys($contract['generated'] ?? []))
        ->map(fn (string $column) => "{$table}.{$column}"));

    expect($generatedColumns->values()->all())->toEqualCanonicalizing($expected->values()->all())
        ->and($expected)->toHaveCount(12);
});

it('keeps every index and constraint name within the 64 characters MySQL allows', function () {
    $database = DB::connection()->getDatabaseName();

    $names = collect(DB::select('select index_name as name from information_schema.statistics where table_schema = ? and table_name like ?', [$database, 'odk\_%']))
        ->merge(DB::select('select constraint_name as name from information_schema.table_constraints where table_schema = ? and table_name like ?', [$database, 'odk\_%']))
        ->pluck('name')
        ->unique();

    expect($names->max(fn (string $name) => strlen($name)))->toBeLessThanOrEqual(64)
        ->and($names)->toContain('odk_texts_natural_unique', 'odk_choices_natural_unique', 'odk_operations_active_lock_unique', 'odk_operations_lock_matches_state');
});

it('refuses an operation that is unlocked but unfinished', function () {
    $operationId = RawRows::insert('odk_operations');

    $releaseLockWithoutFinishing = fn () => DB::table('odk_operations')->where('id', $operationId)->update(['active_lock' => null]);

    expect($releaseLockWithoutFinishing)->toThrow(
        fn (QueryException $exception) => expect($exception->errorInfo[1])->toBe(3819)
    );
});

it('refuses an operation that is finished but still locked', function () {
    $operationId = RawRows::insert('odk_operations');

    $finishWithoutReleasingLock = fn () => DB::table('odk_operations')->where('id', $operationId)->update(['finished_at' => '2026-12-21 09:30:00']);

    expect($finishWithoutReleasingLock)->toThrow(
        fn (QueryException $exception) => expect($exception->errorInfo[1])->toBe(3819)
    );
});

it('accepts an operation that releases its lock as it finishes', function () {
    $operationId = RawRows::insert('odk_operations');

    DB::table('odk_operations')->where('id', $operationId)->update(['active_lock' => null, 'finished_at' => '2026-12-21 09:30:00']);

    expect(DB::table('odk_operations')->where('id', $operationId)->value('active_lock'))->toBeNull();
});
