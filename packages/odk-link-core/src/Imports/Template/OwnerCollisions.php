<?php

namespace Stats4sd\OdkLink\Core\Imports\Template;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Stats4sd\OdkLink\Core\Models\Template;

/**
 * The single definition of a collision: a live template item and an owner's item of the same name under one
 * template. The natural keys include the owner, so the two rows coexist and nothing merges them.
 *
 * No flag is stored: a collision is the coexistence of the two rows. The import reports the ones it caused.
 * Form resolution (C4) must call this for the form's owner and treat each as blocking that owner's build,
 * until the owner renames or deletes its item or the template changes. Other owners are unaffected.
 */
final class OwnerCollisions
{
    /**
     * @param  ?int  $ownerId  Null: every owner.
     * @return list<OwnerCollision>
     */
    public static function of(Template $template, ?int $ownerId = null): array
    {
        $database = $template->getConnection();
        $templateId = (int) $template->getKey();
        $ownedBy = fn (Builder $query, string $column): Builder => $ownerId === null ? $query->whereNotNull($column) : $query->where($column, $ownerId);

        $choices = $ownedBy($database->table('odk_choices as t')
            ->join('odk_choice_lists as l', 'l.id', '=', 't.choice_list_id')
            ->join('odk_choices as o', fn (JoinClause $join) => $join
                ->on('o.choice_list_id', '=', 't.choice_list_id')
                ->on('o.name', '=', 't.name')
                ->on('o.filter_key', '=', 't.filter_key'))
            ->where('l.template_id', $templateId)
            ->whereNull('t.owner_id')
            ->whereNull('t.retired_at'), 'o.owner_id')
            ->get(['t.id', 't.name', 'l.list_name as in', 'o.owner_id']);

        $lists = $ownedBy($database->table('odk_choice_lists as t')
            ->join('odk_choice_lists as o', fn (JoinClause $join) => $join
                ->on('o.template_id', '=', 't.template_id')
                ->on('o.list_name', '=', 't.list_name'))
            ->where('t.template_id', $templateId)
            ->whereNull('t.owner_id')
            ->whereNull('t.retired_at'), 'o.owner_id')
            ->get(['t.id', 't.list_name as name', 'o.owner_id']);

        $modules = $ownedBy($database->table('odk_modules as t')
            ->join('odk_modules as o', fn (JoinClause $join) => $join
                ->on('o.template_id', '=', 't.template_id')
                ->on('o.key', '=', 't.key'))
            ->where('t.template_id', $templateId)
            ->whereNull('t.owner_id')
            ->whereNull('t.retired_at'), 'o.owner_id')
            ->get(['t.id', 't.key as name', 'o.owner_id']);

        // An owner's question is a row of its own module, or of its replacement of a template module. A
        // replacement stands in for the template's content of the module it replaces, so the names it shares
        // with that module are the replacement, not a collision: only another module's questions collide.
        $questions = $database->table('odk_survey_rows as t')
            ->join('odk_module_variants as tv', 'tv.id', '=', 't.module_variant_id')
            ->join('odk_modules as tm', 'tm.id', '=', 'tv.module_id')
            ->join('odk_modules as om', 'om.template_id', '=', 'tm.template_id')
            ->join('odk_module_variants as ov', 'ov.module_id', '=', 'om.id')
            ->join('odk_survey_rows as o', fn (JoinClause $join) => $join
                ->on('o.module_variant_id', '=', 'ov.id')
                ->on('o.name', '=', 't.name'))
            ->where('tm.template_id', $templateId)
            ->whereNull('tm.owner_id')
            ->whereNull('tv.owner_id')
            ->whereNull('t.retired_at')
            ->whereColumn('om.id', '<>', 'tm.id')
            ->whereRaw('coalesce(ov.owner_id, om.owner_id) is not null')
            ->when($ownerId !== null, fn (Builder $query) => $query->whereRaw('coalesce(ov.owner_id, om.owner_id) = ?', [$ownerId]))
            ->selectRaw('t.id, t.name, tm.`key` as `in`, coalesce(ov.owner_id, om.owner_id) as owner_id')
            ->get();

        return [
            ...self::group(OwnerCollision::CHOICE, $choices, $template->title),
            ...self::group(OwnerCollision::CHOICE_LIST, $lists, $template->title),
            ...self::group(OwnerCollision::QUESTION, $questions, $template->title),
            ...self::group(OwnerCollision::MODULE, $modules, $template->title),
        ];
    }

    /**
     * @param  iterable<object>  $rows  One per template item and owner.
     * @return list<OwnerCollision>
     */
    private static function group(string $kind, iterable $rows, string $fallbackIn): array
    {
        $grouped = [];

        foreach ($rows as $row) {
            $grouped[(int) $row->id] ??= ['name' => (string) $row->name, 'in' => (string) ($row->in ?? $fallbackIn), 'owners' => []];
            $grouped[(int) $row->id]['owners'][] = (int) $row->owner_id;
        }

        ksort($grouped);
        $collisions = [];

        foreach ($grouped as $id => $item) {
            $collisions[] = new OwnerCollision($kind, $id, $item['name'], $item['in'], ExistingTemplateContent::distinct($item['owners']));
        }

        return $collisions;
    }
}
