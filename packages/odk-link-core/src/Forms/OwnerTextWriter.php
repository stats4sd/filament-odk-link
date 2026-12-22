<?php

namespace Stats4sd\OdkLink\Core\Forms;

use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Support\MorphAliases;

/**
 * Writes one owner's wording of one text of a survey row or a choice, inside an owner change.
 *
 * The owner's text records the hash of the source it was written against: the template's text for the same
 * item and field in the same language, else in the template's default language, else nothing. Whether the
 * source has changed since is decided on read by comparing hashes, so it does not depend on which of the
 * two was written first.
 */
class OwnerTextWriter
{
    public static function hash(?string $sourceText): ?string
    {
        return $sourceText === null ? null : hash('sha256', $sourceText);
    }

    /**
     * Null removes the owner's text. An empty string is the owner's explicit blank.
     *
     * @return bool Whether the form's resolved text changed. A refreshed source hash alone is not a change.
     */
    public function set(OwnerChange $change, SurveyRow | Choice $item, TextField $field, int $languageId, ?string $text): bool
    {
        $key = [
            'item_type' => MorphAliases::aliasFor($item::class),
            'item_id' => $item->getKey(),
            'field' => $field->value,
            'language_id' => $languageId,
        ];

        $stored = Text::query()->where($key)->where('owner_id', $change->ownerId())->first();

        if ($text === null) {
            return $stored !== null && (bool) $stored->delete();
        }

        $sourceHash = self::hash($this->sourceText($change, [...$key, 'item_id' => $this->sourceItemId($item)]));

        if ($stored === null) {
            Text::query()->create([...$key, 'owner_id' => $change->ownerId(), 'text' => $text, 'source_hash' => $sourceHash]);

            return true;
        }

        $changed = $stored->text !== $text;

        // Unchanged values write nothing.
        $stored->update(['text' => $text, 'source_hash' => $sourceHash]);

        return $changed;
    }

    /**
     * The item whose template text is the source: the item itself, or for a row of an owner's replacement
     * the template's row of the same name in the module it replaces.
     */
    private function sourceItemId(SurveyRow | Choice $item): mixed
    {
        if ($item instanceof Choice) {
            return $item->getKey();
        }

        $variant = $item->variant;

        if ($variant === null || $variant->owner_id === null) {
            return $item->getKey();
        }

        return SurveyRow::query()
            ->where('name', $item->name)
            ->whereIn('module_variant_id', ModuleVariant::query()->where('module_id', $variant->module_id)->whereNull('owner_id')->select('id'))
            ->value('id') ?? $item->getKey();
    }

    /** @param  array{item_type: string, item_id: mixed, field: string, language_id: int}  $key */
    private function sourceText(OwnerChange $change, array $key): ?string
    {
        $languages = array_values(array_unique(array_filter([$key['language_id'], $change->template->default_language_id])));

        $texts = Text::query()
            ->where('item_type', $key['item_type'])
            ->where('item_id', $key['item_id'])
            ->where('field', $key['field'])
            ->whereNull('owner_id')
            ->whereIn('language_id', $languages)
            ->pluck('text', 'language_id');

        foreach ($languages as $languageId) {
            if ($texts->has($languageId)) {
                return (string) $texts->get($languageId);
            }
        }

        return null;
    }
}
