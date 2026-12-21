<?php

namespace Stats4sd\OdkLink\Core\Tests\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Inserts rows through the query builder for the schema tests, which prove what the database itself
 * enforces. Each table has the smallest valid row; a missing parent is inserted on demand. Pass a value
 * to replace a default. Tests of model behaviour use the factories instead.
 */
final class RawRows
{
    private static int $sequence = 0;

    /** @param  array<string, mixed>  $values */
    public static function insert(string $table, array $values = []): int
    {
        $row = array_map(
            static fn (mixed $value): mixed => $value instanceof Closure ? $value() : $value,
            array_merge(self::defaults($table), $values),
        );

        return DB::table($table)->insertGetId($row);
    }

    /** @return array<string, mixed> */
    private static function defaults(string $table): array
    {
        $n = ++self::$sequence;
        $parent = static fn (string $parentTable): Closure => static fn (): int => self::insert($parentTable);

        return match ($table) {
            'teams' => ['name' => "Team {$n}"],
            'users' => ['name' => "User {$n}"],
            'odk_languages' => ['tag' => "x-lang{$n}", 'name' => "Language {$n}"],
            'odk_templates' => ['title' => "Template {$n}", 'settings' => '{}', 'central_form_id' => "template_{$n}"],
            'odk_template_revisions' => ['template_id' => $parent('odk_templates'), 'number' => $n, 'checksum' => hash('sha256', "workbook {$n}"), 'original_filename' => 'workbook.xlsx'],
            'odk_modules' => ['template_id' => $parent('odk_templates'), 'key' => "module_{$n}", 'label' => "Module {$n}"],
            'odk_module_variants' => ['module_id' => $parent('odk_modules')],
            'odk_choice_lists' => ['template_id' => $parent('odk_templates'), 'list_name' => "list_{$n}", 'extra_fields' => '[]'],
            'odk_choices' => ['choice_list_id' => $parent('odk_choice_lists'), 'name' => "choice_{$n}", 'extra' => '[]'],
            'odk_hidden_choices' => ['owner_id' => $parent('teams'), 'choice_id' => $parent('odk_choices')],
            'odk_entity_lists' => ['name' => "entities_{$n}", 'properties' => '[]'],
            'odk_template_attachments' => ['template_id' => $parent('odk_templates'), 'name' => "file_{$n}.csv", 'source' => 'file'],
            'odk_survey_rows' => ['module_variant_id' => $parent('odk_module_variants'), 'name' => "question_{$n}", 'type' => 'text', 'position' => $n, 'extra' => '[]'],
            'odk_owner_languages' => ['owner_id' => $parent('teams'), 'language_id' => $parent('odk_languages')],
            'odk_texts' => ['item_type' => 'odk_survey_row', 'item_id' => $n, 'field' => 'label', 'language_id' => $parent('odk_languages'), 'text' => "Label {$n}"],
            'odk_forms' => ['template_id' => $parent('odk_templates'), 'owner_id' => $parent('teams'), 'title' => "Form {$n}", 'central_form_id' => "form_{$n}"],
            'odk_form_modules' => ['form_id' => $parent('odk_forms'), 'module_id' => $parent('odk_modules')],
            'odk_form_builds' => [
                'form_id' => $parent('odk_forms'),
                'number' => $n,
                'central_version' => "v{$n}",
                'template_revision_id' => $parent('odk_template_revisions'),
                'input_hash' => hash('sha256', "input {$n}"),
                'mapping_hash' => hash('sha256', "mapping {$n}"),
                'manifest' => '{}',
                'mapping' => '[]',
                'progress' => '{}',
            ],
            'odk_projects' => ['owner_id' => $parent('teams'), 'name' => "Project {$n}"],
            'odk_app_users' => ['project_id' => $parent('odk_projects'), 'display_name' => "App user {$n}", 'scope' => 'enumerator'],
            'odk_app_user_forms' => ['app_user_id' => $parent('odk_app_users'), 'form_id' => $parent('odk_forms')],
            'odk_operations' => [
                'subject_type' => 'odk_template',
                'subject_id' => $n,
                'type' => 'template_import',
                'lock_kind' => 'template',
                'active_lock' => 'template',
                'status' => 'queued',
                'counts' => '{}',
                'errors' => '[]',
                'context' => '{}',
                'queued_at' => '2026-12-21 09:00:00',
                'expires_at' => '2026-12-21 10:00:00',
            ],
            'odk_submissions' => [
                'form_id' => $parent('odk_forms'),
                'central_id' => "uuid:submission-{$n}",
                'current_instance_id' => "uuid:submission-{$n}",
                'central_version' => 'v1',
                'submitted_at' => '2026-12-21 09:00:00.123',
                'content' => '{}',
            ],
            'odk_submission_attachments' => ['submission_id' => $parent('odk_submissions'), 'name' => "photo_{$n}.jpg"],
            'odk_data_tables' => ['name' => "table_{$n}", 'label' => "Table {$n}"],
            'odk_data_mappings' => ['template_id' => $parent('odk_templates'), 'data_table_id' => $parent('odk_data_tables')],
            'odk_variables' => ['data_table_id' => $parent('odk_data_tables'), 'name' => "variable_{$n}", 'type' => 'text'],
            'odk_records' => ['submission_id' => $parent('odk_submissions'), 'owner_id' => $parent('teams'), 'data_table_id' => $parent('odk_data_tables'), 'submission_revision' => 1, 'values' => '{}'],
            'odk_entities' => ['entity_list_id' => $parent('odk_entity_lists'), 'uuid' => (string) Str::uuid(), 'label' => "Entity {$n}", 'properties' => '{}'],
        };
    }
}
