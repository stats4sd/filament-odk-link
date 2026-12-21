<?php

namespace Stats4sd\OdkLink\Core\Imports\Template;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Stats4sd\OdkLink\Core\Deletion\StoredMedia;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use stdClass;

/**
 * What a template holds before an import writes: its base content, and the owner content that depends on it.
 *
 * Base content is the only thing an import may update or remove. It is selected here, once, with
 * `template_id = ?` and `owner_id IS NULL` at every level, and everything later works from these ids. Owner
 * content is read for one purpose only: to know which base rows it depends on. It is never a candidate.
 */
final class ExistingTemplateContent
{
    public const string ROW = 'row';

    public const string CHOICE = 'choice';

    /** @var array<int, stdClass> Template modules, by id. */
    public array $modules = [];

    /** @var array<int, stdClass> Template variants of those modules, by id. */
    public array $variants = [];

    /** @var array<int, stdClass> Rows of those variants, by id, retired rows included. */
    public array $rows = [];

    /** @var array<int, stdClass> Template lists, by id. */
    public array $lists = [];

    /** @var array<int, stdClass> Template choices of those lists, by id, retired choices included. */
    public array $choices = [];

    /** @var array<int, stdClass> Template text of those rows and choices, by id. `kind` is `row` or `choice`. */
    public array $texts = [];

    /** @var array<int, stdClass> Attachment definitions, by id. `linked` says a source has been chosen. */
    public array $attachments = [];

    /** @var array<string, array<string, list<int>>> `row:{id}` or `choice:{id}` => text field => owners with their own text. */
    public array $ownerTexts = [];

    /** @var array<int, list<int>> Choice id => owners that hide it. */
    public array $hiddenBy = [];

    /** @var array<int, list<int>> List id => owners with a choice of their own in it. */
    public array $ownerChoicesIn = [];

    /** @var array<int, list<int|null>> List id => owners (null: another template) whose rows use it. */
    public array $ownerRowsUsing = [];

    /** @var array<int, list<int>> Module id => owners with a replacement of it. */
    public array $ownerVariantsOf = [];

    /** @var array<int, list<int>> Module id => owners whose form selects it. */
    public array $formOwnersOf = [];

    public static function load(Template $template): self
    {
        $database = $template->getConnection();
        $templateId = (int) $template->getKey();
        $content = new self;

        $content->modules = self::byId($database->table('odk_modules')->where('template_id', $templateId)->whereNull('owner_id'));
        $content->variants = self::byId($database->table('odk_module_variants')->whereIn('module_id', array_keys($content->modules))->whereNull('owner_id'));
        $content->rows = self::byId($database->table('odk_survey_rows')->whereIn('module_variant_id', array_keys($content->variants)));
        $content->lists = self::byId($database->table('odk_choice_lists')->where('template_id', $templateId)->whereNull('owner_id'));
        $content->choices = self::byId($database->table('odk_choices')->whereIn('choice_list_id', array_keys($content->lists))->whereNull('owner_id'));

        $content->loadTexts($database);
        $content->loadAttachments($database, $templateId);
        $content->loadDependants($database, $templateId);

        return $content;
    }

    /** The template variant of a module, when it has one. */
    public function variantOf(int $moduleId): ?stdClass
    {
        return array_find($this->variants, fn (stdClass $variant): bool => (int) $variant->module_id === $moduleId);
    }

    /**
     * The owners with text of their own on a base row or choice, in any field.
     *
     * @return list<int>
     */
    public function textOwners(string $kind, int $itemId): array
    {
        return self::distinct(array_merge(...array_values($this->ownerTexts["{$kind}:{$itemId}"] ?? [])));
    }

    /**
     * The owners a base choice is kept for: those that hide it and those with text on it.
     *
     * @return list<int>
     */
    public function choiceDependants(int $choiceId): array
    {
        return self::distinct([...($this->hiddenBy[$choiceId] ?? []), ...$this->textOwners(self::CHOICE, $choiceId)]);
    }

    /**
     * @param  list<int|null>  $values
     * @return list<int>
     */
    public static function distinct(array $values): array
    {
        $values = array_values(array_unique(array_map(intval(...), array_filter($values, fn (mixed $value): bool => $value !== null))));
        sort($values);

        return $values;
    }

    private function loadTexts(Connection $database): void
    {
        foreach ([self::ROW => [SurveyRow::class, $this->rows], self::CHOICE => [Choice::class, $this->choices]] as $kind => [$class, $items]) {
            foreach (array_chunk(array_keys($items), 5000) as $ids) {
                $texts = $database->table('odk_texts')
                    ->where('item_type', MorphAliases::aliasFor($class))
                    ->whereIn('item_id', $ids)
                    ->get(['id', 'item_id', 'field', 'language_id', 'owner_id', 'text']);

                foreach ($texts as $text) {
                    if ($text->owner_id === null) {
                        $text->kind = $kind;
                        $this->texts[(int) $text->id] = $text;

                        continue;
                    }

                    // An owner's wording: only the fact that it exists is kept, never the row.
                    $this->ownerTexts["{$kind}:{$text->item_id}"][(string) $text->field][] = (int) $text->owner_id;
                }
            }
        }
    }

    private function loadAttachments(Connection $database, int $templateId): void
    {
        $this->attachments = self::byId($database->table('odk_template_attachments')->where('template_id', $templateId));

        $withFile = StoredMedia::query()
            ->where('model_type', MorphAliases::aliasFor(TemplateAttachment::class))
            ->whereIn('model_id', array_keys($this->attachments))
            ->pluck('model_id')
            ->all();

        foreach ($this->attachments as $id => $attachment) {
            $attachment->linked = $attachment->source !== 'file' || in_array($id, $withFile, false);
        }
    }

    private function loadDependants(Connection $database, int $templateId): void
    {
        $choiceIds = array_keys($this->choices);
        $listIds = array_keys($this->lists);
        $moduleIds = array_keys($this->modules);

        foreach ($database->table('odk_hidden_choices')->whereIn('choice_id', $choiceIds)->get(['choice_id', 'owner_id']) as $hidden) {
            $this->hiddenBy[(int) $hidden->choice_id][] = (int) $hidden->owner_id;
        }

        foreach ($database->table('odk_choices')->whereIn('choice_list_id', $listIds)->whereNotNull('owner_id')->distinct()->get(['choice_list_id', 'owner_id']) as $choice) {
            $this->ownerChoicesIn[(int) $choice->choice_list_id][] = (int) $choice->owner_id;
        }

        // Rows that use a template list and are not the template's own: an owner's module or replacement.
        $rowsUsingLists = $database->table('odk_survey_rows as r')
            ->join('odk_module_variants as v', 'v.id', '=', 'r.module_variant_id')
            ->join('odk_modules as m', 'm.id', '=', 'v.module_id')
            ->whereIn('r.choice_list_id', $listIds)
            ->where(fn (Builder $query) => $query
                ->whereNotNull('v.owner_id')
                ->orWhereNotNull('m.owner_id')
                ->orWhere('m.template_id', '<>', $templateId))
            ->distinct()
            ->selectRaw('r.choice_list_id, coalesce(v.owner_id, m.owner_id) as owner_id')
            ->get();

        foreach ($rowsUsingLists as $row) {
            $this->ownerRowsUsing[(int) $row->choice_list_id][] = $row->owner_id === null ? null : (int) $row->owner_id;
        }

        foreach ($database->table('odk_module_variants')->whereIn('module_id', $moduleIds)->whereNotNull('owner_id')->get(['module_id', 'owner_id']) as $variant) {
            $this->ownerVariantsOf[(int) $variant->module_id][] = (int) $variant->owner_id;
        }

        $selections = $database->table('odk_form_modules as fm')
            ->join('odk_forms as f', fn (JoinClause $join) => $join->on('f.id', '=', 'fm.form_id'))
            ->whereIn('fm.module_id', $moduleIds)
            ->get(['fm.module_id', 'f.owner_id']);

        foreach ($selections as $selection) {
            $this->formOwnersOf[(int) $selection->module_id][] = (int) $selection->owner_id;
        }
    }

    /** @return array<int, stdClass> */
    private static function byId(Builder $query): array
    {
        $rows = [];

        foreach ($query->orderBy('id')->get() as $row) {
            $rows[(int) $row->id] = $row;
        }

        return $rows;
    }
}
