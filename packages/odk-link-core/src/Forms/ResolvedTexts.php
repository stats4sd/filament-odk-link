<?php

namespace Stats4sd\OdkLink\Core\Forms;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedLanguage;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedText;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Support\MorphAliases;

/**
 * The text of a set of survey rows and choices for one owner, loaded once: the template's and that owner's,
 * and no other owner's.
 *
 * For each field and each of the form's languages: the owner's text in that language when it has a row,
 * else the template's in that language, else none. A language is never filled from another.
 *
 * An owner's text is stale when the source it was written against has changed: its stored `source_hash`
 * is not the hash of the template's text in the same language, else in the template's default language.
 * This is decided here, on read, so it does not matter which of the two was written first.
 */
class ResolvedTexts
{
    /** @var array<string, array<string, array<int, string>>> `{type}:{item id}` => field => language id => text. */
    private array $ofTemplate = [];

    /** @var array<string, array<string, array<int, array{text: string, hash: ?string}>>> */
    private array $ofOwner = [];

    /**
     * @param  list<ResolvedLanguage>  $languages
     * @param  list<int>  $rowIds
     * @param  list<int>  $choiceIds
     */
    public function __construct(
        Connection $database,
        int $ownerId,
        private array $languages,
        private ?int $templateDefaultLanguageId,
        array $rowIds,
        array $choiceIds,
    ) {
        $items = [MorphAliases::aliasFor(SurveyRow::class) => $rowIds, MorphAliases::aliasFor(Choice::class) => $choiceIds];

        foreach ($items as $type => $ids) {
            if ($ids === []) {
                continue;
            }

            $texts = $database->table('odk_texts')
                ->where('item_type', $type)
                ->whereIn('item_id', $ids)
                ->where(fn (Builder $visible) => $visible->whereNull('owner_id')->orWhere('owner_id', $ownerId))
                ->get(['item_id', 'field', 'language_id', 'owner_id', 'text', 'source_hash']);

            foreach ($texts as $text) {
                $key = "{$type}:{$text->item_id}";

                if ($text->owner_id === null) {
                    $this->ofTemplate[$key][(string) $text->field][(int) $text->language_id] = (string) $text->text;
                } else {
                    $this->ofOwner[$key][(string) $text->field][(int) $text->language_id] = ['text' => (string) $text->text, 'hash' => $text->source_hash];
                }
            }
        }
    }

    /**
     * @param  int  $sourceItemId  The item whose template text is the source: the item itself, or for a row of a replacement the template's row it stands for.
     * @return array<string, array<string, ResolvedText>> Field => language tag => text.
     */
    public function of(string $type, int $itemId, int $sourceItemId): array
    {
        $own = $this->ofTemplate["{$type}:{$itemId}"] ?? [];
        $source = $this->ofTemplate["{$type}:{$sourceItemId}"] ?? [];
        $owner = $this->ofOwner["{$type}:{$itemId}"] ?? [];
        $resolved = [];

        foreach (array_unique([...array_keys($own), ...array_keys($owner)]) as $field) {
            foreach ($this->languages as $language) {
                $written = $owner[$field][$language->id] ?? null;

                if ($written !== null) {
                    $sourceText = $source[$field][$language->id] ?? ($this->templateDefaultLanguageId === null ? null : ($source[$field][$this->templateDefaultLanguageId] ?? null));
                    $resolved[$field][$language->tag] = new ResolvedText($written['text'], ResolvedText::OWNER, $written['hash'] !== OwnerTextWriter::hash($sourceText));

                    continue;
                }

                if (isset($own[$field][$language->id])) {
                    $resolved[$field][$language->tag] = new ResolvedText($own[$field][$language->id], ResolvedText::TEMPLATE);
                }
            }
        }

        return $resolved;
    }
}
