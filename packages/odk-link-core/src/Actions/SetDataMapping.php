<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedRow;
use Stats4sd\OdkLink\Core\Models\DataMapping;
use Stats4sd\OdkLink\Core\Models\DataTable;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Support\TemplateLock;

/**
 * Sends the answers of a template's top level, or of one of its repeats, to a data table the administrator
 * chooses instead of the one made by default. Forms built afterwards use it; a build already made keeps the
 * mapping it was made with.
 *
 * The table left behind goes, with its shared variables, when nothing else maps to it, it holds no record
 * and no owner has a variable in it. The new table's variables are made when a form is next built. Every
 * form of the template is marked as possibly out of date. The table it already maps to writes nothing.
 */
class SetDataMapping
{
    public function __construct(
        private AccessGate $gate,
        private TemplateLock $lock,
        private MarkFormsStale $stale,
    ) {}

    /**
     * @param  string  $path  `''` for the top level, or the path of a repeat (`/crop_rep/plot_rep`).
     *
     * @throws AccessDenied|OwnerInactive
     * @throws OwnerContentRefused `mapping_path_unknown`, `mapping_table_not_permitted` or `variable_type_conflict`; nothing is changed
     */
    public function handle(Actor $by, Template $template, string $path, DataTable $table): DataMapping
    {
        $this->gate->authorize($by, Ability::TemplatesManage, Access::Change, $template);

        return $template->getConnection()->transaction(function () use ($template, $path, $table): DataMapping {
            $this->lock->exclusive($template);

            $template = Template::query()->findOrFail($template->getKey());
            $table = DataTable::query()->findOrFail($table->getKey());
            $rows = $this->baseRows($template);
            $repeats = $this->repeatPaths($rows);

            if ($path !== '' && ! isset($repeats[$path])) {
                throw OwnerContentRefused::because(OwnerContentRefused::MAPPING_PATH_UNKNOWN, ['path' => $path]);
            }

            if ($table->owner_id !== null && $table->owner_id !== $template->owner_id) {
                throw OwnerContentRefused::because(OwnerContentRefused::MAPPING_TABLE_NOT_PERMITTED);
            }

            $mapping = DataMapping::query()->where('template_id', $template->getKey())->whereNull('owner_id')->where('path', $path)->first();

            if ($mapping !== null && (int) $mapping->data_table_id === (int) $table->getKey()) {
                return $mapping;
            }

            $this->assertNoTypeConflict($rows, $repeats, $path, $table);

            $previousTableId = $mapping?->data_table_id;

            $mapping ??= new DataMapping(['template_id' => $template->getKey(), 'path' => $path]);
            $mapping->fill(['data_table_id' => $table->getKey(), 'is_override' => true])->save();

            if ($previousTableId !== null) {
                $this->removeTableLeftBehind($template, (int) $previousTableId);
            }

            $this->stale->forTemplate($template, MarkFormsStale::DATA_MAPPING);

            return $mapping;
        });
    }

    /** @return list<object{name: string, type: string, path: string}> The live rows of the template's own content. */
    private function baseRows(Template $template): array
    {
        return $template->getConnection()->table('odk_survey_rows as r')
            ->join('odk_module_variants as v', 'v.id', '=', 'r.module_variant_id')
            ->join('odk_modules as m', 'm.id', '=', 'v.module_id')
            ->where('m.template_id', $template->getKey())
            ->whereNull('m.owner_id')
            ->whereNull('m.retired_at')
            ->whereNull('v.owner_id')
            ->whereNull('r.retired_at')
            ->get(['r.name', 'r.type', 'r.path'])
            ->all();
    }

    /**
     * @param  list<object{name: string, type: string, path: string}>  $rows
     * @return array<string, true>
     */
    private function repeatPaths(array $rows): array
    {
        $paths = [];

        foreach ($rows as $row) {
            if (ResolvedRow::typeParts((string) $row->type)[0] === 'begin_repeat') {
                $paths["{$row->path}/{$row->name}"] = true;
            }
        }

        return $paths;
    }

    /**
     * A question whose answers would land in the table beside a variable of its name and another type.
     *
     * @param  list<object{name: string, type: string, path: string}>  $rows
     * @param  array<string, true>  $repeats
     *
     * @throws OwnerContentRefused
     */
    private function assertNoTypeConflict(array $rows, array $repeats, string $path, DataTable $table): void
    {
        $types = $table->getConnection()->table('odk_variables')
            ->where('data_table_id', $table->getKey())
            ->whereNull('retired_at')
            ->pluck('type', 'name');

        foreach ($rows as $row) {
            $baseType = ResolvedRow::typeParts((string) $row->type)[0];

            if (str_starts_with((string) $row->name, '__end:') || in_array($baseType, ResolvedRow::WITHOUT_ANSWER, true)) {
                continue;
            }

            if ($this->nearestRepeat((string) $row->path, $repeats) !== $path) {
                continue;
            }

            if ($types->has($row->name) && (string) $types->get($row->name) !== $baseType) {
                throw OwnerContentRefused::because(OwnerContentRefused::VARIABLE_TYPE_CONFLICT, [
                    'name' => (string) $row->name,
                    'table' => (string) $table->name,
                    'existing' => (string) $types->get($row->name),
                    'incoming' => $baseType,
                ]);
            }
        }
    }

    /** @param  array<string, true>  $repeats */
    private function nearestRepeat(string $path, array $repeats): string
    {
        while ($path !== '' && ! isset($repeats[$path])) {
            $path = substr($path, 0, (int) strrpos($path, '/'));
        }

        return $path;
    }

    /** The rule of the import for the table of a repeat that left the workbook. */
    private function removeTableLeftBehind(Template $template, int $tableId): void
    {
        $database = $template->getConnection();

        $stillUsed = $database->table('odk_data_mappings')->where('data_table_id', $tableId)->exists()
            || $database->table('odk_records')->where('data_table_id', $tableId)->exists()
            || $database->table('odk_variables')->where('data_table_id', $tableId)->whereNotNull('owner_id')->exists();

        if ($stillUsed) {
            return;
        }

        $database->table('odk_variables')->where('data_table_id', $tableId)->whereNull('owner_id')->delete();
        $database->table('odk_data_tables')->where('id', $tableId)->delete();
    }
}
