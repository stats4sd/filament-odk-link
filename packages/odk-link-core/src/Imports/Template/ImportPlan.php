<?php

namespace Stats4sd\OdkLink\Core\Imports\Template;

use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueCode;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedChoice;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedSurveyRow;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedWorkbook;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookIssue;
use stdClass;

/**
 * The decisions of an import that need no query: which stored choice an incoming choice is, and which
 * removal and addition look like a rename. Pure functions over what was loaded and what was parsed.
 */
final class ImportPlan
{
    /**
     * Matches the incoming choices of one list to its stored template choices.
     *
     * First on `(name, filter_key)`. Then, for a name with exactly one stored and exactly one incoming choice
     * left over, those two are the same choice: it moved to another parent, or the list gained or lost its
     * filter. With more than one candidate on either side nothing is guessed.
     *
     * @param  array<int, stdClass>  $stored  Template choices of the list, by id.
     * @param  list<ParsedChoice>  $incoming
     * @return array<int, int> Index in `$incoming` => stored id.
     */
    public static function matchChoices(array $stored, array $incoming): array
    {
        $byKey = [];

        foreach ($stored as $id => $choice) {
            $byKey[self::choiceKey((string) $choice->name, (string) $choice->filter_key)] ??= $id;
        }

        $matched = [];
        $taken = [];

        foreach ($incoming as $index => $choice) {
            $id = $byKey[self::choiceKey($choice->name, $choice->filterKey)] ?? null;

            if ($id !== null && ! isset($taken[$id])) {
                $matched[$index] = $id;
                $taken[$id] = true;
            }
        }

        $storedLeft = [];
        $incomingLeft = [];

        foreach ($stored as $id => $choice) {
            if (! isset($taken[$id])) {
                $storedLeft[(string) $choice->name][] = $id;
            }
        }

        foreach ($incoming as $index => $choice) {
            if (! isset($matched[$index])) {
                $incomingLeft[$choice->name][] = $index;
            }
        }

        foreach ($incomingLeft as $name => $indexes) {
            if (count($indexes) === 1 && count($storedLeft[$name] ?? []) === 1) {
                $matched[$indexes[0]] = $storedLeft[$name][0];
            }
        }

        return $matched;
    }

    /**
     * Reports each removal that sits beside an addition which looks like the same item under a new name.
     * Nothing is moved: a workbook has no identifier but its names, so a rename is never assumed.
     *
     * @return list<WorkbookIssue>
     */
    public static function possibleRenames(ExistingTemplateContent $existing, ParsedWorkbook $workbook, WrittenContent $written): array
    {
        return [
            ...self::questionRenames($existing, $workbook, $written),
            ...self::choiceRenames($existing, $workbook, $written),
        ];
    }

    /** @return list<WorkbookIssue> */
    private static function questionRenames(ExistingTemplateContent $existing, ParsedWorkbook $workbook, WrittenContent $written): array
    {
        $issues = [];

        foreach ($workbook->modules as $module) {
            $added = array_values(array_filter($written->addedRows[$module->key] ?? [], fn (ParsedSurveyRow $row): bool => ! $row->isClosing));
            $variantId = $written->variantIds[$module->key] ?? null;

            if ($added === [] || $variantId === null) {
                continue;
            }

            $stored = array_filter($existing->rows, fn (stdClass $row): bool => (int) $row->module_variant_id === $variantId && $row->retired_at === null);
            uasort($stored, fn (stdClass $a, stdClass $b): int => [(int) $a->position, (int) $a->id] <=> [(int) $b->position, (int) $b->id]);

            $namesInModule = array_fill_keys(array_map(fn (ParsedSurveyRow $incoming): string => $incoming->name, $module->rows), true);
            $unchanged = [];
            $removed = [];
            $slot = '';

            foreach ($stored as $id => $row) {
                if (isset($written->matchedRowIds[$id])) {
                    // A matched row that moved to another module is not a landmark of this one.
                    if (isset($namesInModule[(string) $row->name])) {
                        $unchanged[(string) $row->name] = true;
                        $slot = (string) $row->name;
                    }

                    continue;
                }

                if (! str_starts_with((string) $row->name, ParsedSurveyRow::CLOSING_PREFIX)) {
                    $removed[] = [
                        'name' => (string) $row->name,
                        'signature' => (string) $row->type,
                        'label' => self::storedLabel($existing, ExistingTemplateContent::ROW, $id, $written->defaultLanguageId),
                        'slot' => $slot,
                        'owner_content' => $existing->textOwners(ExistingTemplateContent::ROW, $id) !== [],
                    ];
                }
            }

            $candidates = [];
            $slot = '';

            foreach ($module->rows as $row) {
                if (isset($unchanged[$row->name])) {
                    $slot = $row->name;

                    continue;
                }

                if (in_array($row, $added, true)) {
                    $candidates[] = [
                        'name' => $row->name,
                        'signature' => $row->type,
                        'label' => $written->defaultLanguageTag === null ? null : $row->text(TextField::Label, $written->defaultLanguageTag),
                        'slot' => $slot,
                    ];
                }
            }

            foreach (self::pair($removed, $candidates) as [$from, $to]) {
                $issues[] = IssueCode::PossibleRename->issue('survey', params: [
                    'kind' => 'question', 'from' => $from['name'], 'to' => $to['name'], 'in' => $module->key, 'owner_content' => $from['owner_content'],
                ]);
            }
        }

        return $issues;
    }

    /** @return list<WorkbookIssue> */
    private static function choiceRenames(ExistingTemplateContent $existing, ParsedWorkbook $workbook, WrittenContent $written): array
    {
        $issues = [];

        foreach ($workbook->choiceLists as $list) {
            $added = $written->addedChoices[$list->listName] ?? [];
            $listId = $written->listIds[$list->listName] ?? null;

            if ($added === [] || $listId === null) {
                continue;
            }

            $stored = array_filter($existing->choices, fn (stdClass $choice): bool => (int) $choice->choice_list_id === $listId && $choice->retired_at === null);
            uasort($stored, fn (stdClass $a, stdClass $b): int => [(int) $a->position, (int) $a->id] <=> [(int) $b->position, (int) $b->id]);

            $unchanged = [];
            $removed = [];
            $slot = '';

            foreach ($stored as $id => $choice) {
                $key = self::choiceKey((string) $choice->name, (string) $choice->filter_key);

                if (isset($written->matchedChoiceIds[$id])) {
                    $unchanged[$id] = true;
                    $slot = $key;

                    continue;
                }

                $removed[] = [
                    'name' => (string) $choice->name,
                    'signature' => (string) $choice->filter_key,
                    'label' => self::storedLabel($existing, ExistingTemplateContent::CHOICE, $id, $written->defaultLanguageId),
                    'slot' => $slot,
                    'owner_content' => $existing->choiceDependants($id) !== [],
                ];
            }

            $candidates = [];
            $slot = '';

            foreach ($list->choices as $choice) {
                if (! in_array($choice, $added, true)) {
                    $slot = self::choiceKey($choice->name, $choice->filterKey);

                    continue;
                }

                $candidates[] = [
                    'name' => $choice->name,
                    'signature' => $choice->filterKey,
                    'label' => self::incomingChoiceLabel($choice, $written->defaultLanguageTag),
                    'slot' => $slot,
                ];
            }

            foreach (self::pair($removed, $candidates) as [$from, $to]) {
                $issues[] = IssueCode::PossibleRename->issue('choices', params: [
                    'kind' => 'choice', 'from' => $from['name'], 'to' => $to['name'], 'in' => $list->listName, 'owner_content' => $from['owner_content'],
                ]);
            }
        }

        return $issues;
    }

    /**
     * Pairs each removed item with at most one added item: the same type (for a choice, the same filter) and
     * the same default-language label, or the same place among the items that did not change.
     *
     * @param  list<array{name: string, signature: string, label: ?string, slot: string, owner_content: bool}>  $removed
     * @param  list<array{name: string, signature: string, label: ?string, slot: string}>  $added
     * @return list<array{0: array{name: string, signature: string, label: ?string, slot: string, owner_content: bool}, 1: array{name: string, signature: string, label: ?string, slot: string}}>
     */
    private static function pair(array $removed, array $added): array
    {
        $pairs = [];

        foreach ($removed as $from) {
            foreach ($added as $index => $to) {
                $sameContent = $from['signature'] === $to['signature'] && $from['label'] !== null && $from['label'] === $to['label'];

                if ($sameContent || $from['slot'] === $to['slot']) {
                    $pairs[] = [$from, $to];
                    unset($added[$index]);

                    break;
                }
            }
        }

        return $pairs;
    }

    private static function storedLabel(ExistingTemplateContent $existing, string $kind, int $itemId, ?int $languageId): ?string
    {
        if ($languageId === null) {
            return null;
        }

        foreach ($existing->texts as $text) {
            if ($text->kind === $kind && (int) $text->item_id === $itemId && $text->field === TextField::Label->value && (int) $text->language_id === $languageId) {
                return (string) $text->text;
            }
        }

        return null;
    }

    private static function incomingChoiceLabel(ParsedChoice $choice, ?string $languageTag): ?string
    {
        foreach ($choice->texts as $text) {
            if ($text->field === TextField::Label && $text->languageTag === $languageTag) {
                return $text->text;
            }
        }

        return null;
    }

    private static function choiceKey(string $name, string $filterKey): string
    {
        return $name . "\0" . $filterKey;
    }
}
