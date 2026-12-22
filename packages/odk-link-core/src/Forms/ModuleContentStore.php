<?php

namespace Stats4sd\OdkLink\Core\Forms;

use Illuminate\Database\Query\Builder;
use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Imports\Template\Canonical;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedSurveyRow;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Support\MorphAliases;

/**
 * Reads a module variant as content, and stores content as an owner's variant.
 *
 * Storing replaces the variant's rows with the content. A row whose name is in both keeps its id, so text
 * written on it stays attached, whether or not the content repeats it; a row that is no longer there goes
 * with its text. Nothing is written for a
 * row or a text that is already as the content has it. Used inside an owner change only.
 */
class ModuleContentStore
{
    public function __construct(private OwnerTextWriter $texts) {}

    /**
     * The live rows of a variant with their text: the template's text for the template's variant, the
     * owner's for an owner's.
     */
    public function read(ModuleVariant $variant): ModuleContent
    {
        $rows = SurveyRow::query()
            ->where('module_variant_id', $variant->getKey())
            ->whereNull('retired_at')
            ->orderBy('position')
            ->orderBy('id')
            ->get();

        $ownerId = $variant->owner_id ?? $variant->module?->owner_id;
        $tags = Language::query()->pluck('tag', 'id');
        $texts = [];

        $stored = Text::query()
            ->where('item_type', MorphAliases::aliasFor(SurveyRow::class))
            ->whereIn('item_id', $rows->modelKeys())
            ->when($ownerId === null, fn ($query) => $query->whereNull('owner_id'), fn ($query) => $query->where('owner_id', $ownerId))
            ->toBase()
            ->get(['item_id', 'field', 'language_id', 'text']);

        foreach ($stored as $text) {
            $texts[(int) $text->item_id][(string) $text->field][(string) $tags[$text->language_id]] = (string) $text->text;
        }

        return new ModuleContent($rows->map(fn (SurveyRow $row): ModuleRow => new ModuleRow(
            name: $row->isClosing() ? '' : (string) $row->name,
            type: (string) $row->type,
            columns: array_map(fn (string $column): ?string => $row->getAttribute($column), array_combine(ParsedSurveyRow::COLUMNS, ParsedSurveyRow::COLUMNS)),
            extra: array_column($row->extra ?? [], 'value', 'header'),
            texts: $texts[(int) $row->getKey()] ?? [],
        ))->all());
    }

    /**
     * @param  array<string, string>  $renames  Stored name => its name in the content, for a row that keeps its id under a new name.
     * @param  list<string>  $exactTextOf  Names of rows whose owner text becomes exactly the given text: what the content leaves out is removed.
     * @param  bool  $mayBeEmpty  An owner's own module may hold no question yet; a replacement may not.
     * @return bool Whether anything was written.
     *
     * @throws OwnerContentRefused with every reason the content cannot be stored; nothing is written
     */
    public function write(OwnerChange $change, ModuleVariant $variant, ModuleContent $content, array $renames = [], bool $mayBeEmpty = false, array $exactTextOf = []): bool
    {
        $languages = Language::query()->pluck('id', 'tag')->map(fn (mixed $id): int => (int) $id)->all();
        $listIds = $this->listIds($change, $content->listNames());
        $problems = $content->problems(array_map(strval(...), array_keys($languages)));

        foreach ($content->listNames() as $listName) {
            if (! isset($listIds[$listName])) {
                $problems[] = ['reason' => OwnerContentRefused::LIST_UNKNOWN, 'params' => ['list' => $listName]];
            }
        }

        if ($mayBeEmpty) {
            $problems = array_values(array_filter($problems, fn (array $problem): bool => $problem['reason'] !== OwnerContentRefused::REPLACEMENT_EMPTY));
        }

        if ($problems !== []) {
            throw OwnerContentRefused::forContent($problems);
        }

        $stored = [];

        foreach (SurveyRow::query()->where('module_variant_id', $variant->getKey())->get() as $row) {
            $stored[$renames[$row->name] ?? $row->name] = $row;
        }

        $wantedNames = array_fill_keys(array_column($content->rows, 'name'), true);
        $changed = $this->remove(array_diff_key($stored, $wantedNames));
        $kept = [];

        foreach ($content->rows as $row) {
            $attributes = [
                'name' => $row['name'],
                'type' => $row['row']->type,
                'position' => $row['position'],
                'path' => $row['path'],
                'choice_list_id' => $row['listName'] === null ? null : $listIds[$row['listName']],
                'attachment_name' => $row['attachmentName'],
                ...array_map(fn (string $column): ?string => $row['row']->columns[$column] ?? null, array_combine(ParsedSurveyRow::COLUMNS, ParsedSurveyRow::COLUMNS)),
                'retired_at' => null,
            ];

            $model = $stored[$row['name']] ?? new SurveyRow(['module_variant_id' => $variant->getKey()]);
            $model->fill($attributes);
            $extra = ModuleContent::extraPairs($row['row']->extra);

            // MySQL reorders the keys of a stored JSON object, so the cast's own comparison would see a change.
            if (! $model->exists || ! Canonical::same($model->extra, $extra)) {
                $model->extra = $extra;
            }

            if ($model->isDirty()) {
                $model->save();
                $changed = true;
            }

            $kept[] = [$model, $row['isClosing'] ? [] : $row['row']->texts, in_array($row['name'], $exactTextOf, true)];
        }

        $changed = $this->writeTexts($change, $kept, $languages) || $changed;

        $this->rehash($variant);

        return $changed;
    }

    /** Recomputes the variant's content hash from what is stored. */
    public function rehash(ModuleVariant $variant): void
    {
        $variant->update(['content_hash' => $this->read($variant)->hash()]);
    }

    /**
     * Removes rows with all their text. No foreign key covers the polymorphic text, so it goes first.
     *
     * @param  array<string, SurveyRow>  $rows
     */
    public function remove(array $rows): bool
    {
        if ($rows === []) {
            return false;
        }

        $ids = array_map(fn (SurveyRow $row): mixed => $row->getKey(), array_values($rows));

        Text::query()->where('item_type', MorphAliases::aliasFor(SurveyRow::class))->whereIn('item_id', $ids)->delete();
        SurveyRow::query()->whereKey($ids)->delete();

        return true;
    }

    /**
     * Writes the given text as the owner's. Text the content does not mention is kept: an owner's wording
     * of a row that stays is removed only with `SetOwnerText`.
     *
     * @param  list<array{0: SurveyRow, 1: array<string, array<string, string>>, 2: bool}>  $rows
     * @param  array<string, int>  $languages
     */
    private function writeTexts(OwnerChange $change, array $rows, array $languages): bool
    {
        $changed = false;
        $tags = array_flip($languages);

        foreach ($rows as [$row, $texts, $exact]) {
            if ($exact) {
                $stored = Text::query()
                    ->where('item_type', MorphAliases::aliasFor(SurveyRow::class))
                    ->where('item_id', $row->getKey())
                    ->where('owner_id', $change->ownerId())
                    ->get();

                foreach ($stored as $text) {
                    if (! isset($texts[$text->field->value][$tags[(int) $text->language_id] ?? ''])) {
                        $text->delete();
                        $changed = true;
                    }
                }
            }

            foreach ($texts as $field => $byTag) {
                foreach ($byTag as $tag => $text) {
                    $changed = $this->texts->set($change, $row, TextField::from($field), $languages[$tag], (string) $text) || $changed;
                }
            }
        }

        return $changed;
    }

    /**
     * The list each name stands for: the template's live list, else the owner's own.
     *
     * @param  list<string>  $listNames
     * @return array<string, int>
     */
    private function listIds(OwnerChange $change, array $listNames): array
    {
        if ($listNames === []) {
            return [];
        }

        $lists = ChoiceList::query()
            ->where('template_id', $change->template->getKey())
            ->whereIn('list_name', $listNames)
            ->whereNull('retired_at')
            ->toBase()
            ->where(fn (Builder $query) => $query->whereNull('owner_id')->orWhere('owner_id', $change->ownerId()))
            ->orderByDesc('owner_key')
            ->get(['id', 'list_name']);

        $ids = [];

        foreach ($lists as $list) {
            // The owner's first, then the template's over it.
            $ids[(string) $list->list_name] = (int) $list->id;
        }

        return $ids;
    }
}
