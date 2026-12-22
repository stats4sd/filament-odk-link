<?php

namespace Stats4sd\OdkLink\Core\Forms\Build;

use Stats4sd\OdkLink\Core\Contracts\ChoiceListCsv;
use Stats4sd\OdkLink\Core\Contracts\ChoiceListCsvProvider;
use Stats4sd\OdkLink\Core\Contracts\ChoiceListCsvRequest;
use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedChoice;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedLanguage;

/**
 * The package's own table for a choice-list attachment: `name`, `label` (the default language's), one
 * `label_{tag}` per language of the form, then the list's other columns under their original headings. One
 * row per choice of the form, in the form's order, so a hidden choice is absent and an owner's is there, as
 * in the workbook. `filter_key` is internal and is not written.
 */
class DefaultChoiceListCsv implements ChoiceListCsvProvider
{
    public function csvFor(ChoiceListCsvRequest $request): ChoiceListCsv
    {
        $tags = array_map(fn (ResolvedLanguage $language): string => $language->tag, $request->languages);
        $defaultTag = $request->defaultLanguage?->tag;

        $headers = ['name', 'label', ...array_map(fn (string $tag): string => "label_{$tag}", $tags), ...$request->list->extraFields];

        $rows = array_map(function (ResolvedChoice $choice) use ($tags, $defaultTag, $request): array {
            $extra = array_column($choice->extra, 'value', 'header');

            return [
                $choice->name,
                self::label($choice, $defaultTag),
                ...array_map(fn (string $tag): string => self::label($choice, $tag), $tags),
                ...array_map(fn (string $header): string => (string) ($extra[$header] ?? ''), $request->list->extraFields),
            ];
        }, $request->list->choices);

        return new ChoiceListCsv($headers, $rows);
    }

    private static function label(ResolvedChoice $choice, ?string $tag): string
    {
        return $tag === null ? '' : (string) $choice->text(TextField::Label, $tag)?->text;
    }
}
