<?php

namespace Stats4sd\OdkLink\Core\Imports\Template;

use Illuminate\Database\Connection;
use LogicException;
use Stats4sd\OdkLink\Core\Enums\AttachmentSource;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueCode;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedChoice;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedSurveyRow;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedText;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedWorkbook;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use stdClass;

/**
 * Brings a template's base content in line with a parsed workbook: inserts what is new, updates what
 * differs, and touches nothing that is the same. It removes only template text whose cell is now blank;
 * everything else that left the workbook is the sweeper's.
 *
 * Every stored row is compared in PHP first, so an unchanged row keeps its `updated_at` and a second import
 * of the same content writes nothing. New rows go in with the query builder in bulk, with explicit
 * timestamps and encoded JSON: no model event is relied on. A row is never written with an owner, and text
 * is only written to ids that came from base content.
 */
class TemplateContentWriter
{
    private const int ROWS_PER_INSERT = 500;

    private const int TEXTS_PER_INSERT = 1000;

    private const int TEXTS_PER_UPDATE = 500;

    private Connection $database;

    private string $now;

    private TemplateImportReport $report;

    /** @var array<string, int> Language tag => id. */
    private array $languages = [];

    /** @var array<string, int> `{list id}\0{name}\0{filter key}` => choice id, for every choice of the workbook. */
    private array $choiceIds = [];

    public function write(Template $template, ParsedWorkbook $workbook, ExistingTemplateContent $existing, TemplateImportReport $report): WrittenContent
    {
        $this->database = $template->getConnection();
        $this->now = now()->format('Y-m-d H:i:s');
        $this->report = $report;
        $this->choiceIds = [];
        $this->languages = array_map(intval(...), $this->database->table('odk_languages')->pluck('id', 'tag')->all());

        $written = new WrittenContent;

        $this->writeSettings($template, $workbook, $written);
        $this->writeLists($template, $workbook, $existing, $written);
        $this->writeChoices($workbook, $existing, $written);
        $this->writeModules($template, $workbook, $existing, $written);
        $this->writeRows($workbook, $existing, $written);
        $this->writeTexts($workbook, $existing, $written);
        $this->writeAttachments($template, $workbook, $existing, $written);

        return $written;
    }

    /** Stores each module's content hash on its template variant, where it differs. The hash comes from the workbook, never from stored values. */
    public function writeContentHashes(Template $template, ParsedWorkbook $workbook, ExistingTemplateContent $existing, WrittenContent $written): void
    {
        $this->database = $template->getConnection();
        $this->now = now()->format('Y-m-d H:i:s');

        foreach ($workbook->modules as $module) {
            $variant = $existing->variants[$written->variantIds[$module->key]] ?? null;

            if ($variant !== null && $variant->content_hash !== $module->contentHash) {
                $this->update('odk_module_variants', (int) $variant->id, ['content_hash' => $module->contentHash]);
            }
        }
    }

    /** Settings and the default language follow the workbook only when it has a settings sheet; without one the stored values stay. */
    private function writeSettings(Template $template, ParsedWorkbook $workbook, WrittenContent $written): void
    {
        if ($workbook->settings->sheetPresent) {
            $defaultLanguageId = $workbook->settings->defaultLanguageTag === null ? null : $this->languageId($workbook->settings->defaultLanguageTag);
            $changes = [];

            if (! Canonical::same($template->settings ?? [], $workbook->settings->values)) {
                $changes['settings'] = $workbook->settings->values;
            }

            if (($template->default_language_id === null ? null : (int) $template->default_language_id) !== $defaultLanguageId) {
                $changes['default_language_id'] = $defaultLanguageId;
            }

            if ($changes !== []) {
                $template->forceFill($changes)->save();
                $this->report->settingsChanged();
            }
        }

        $written->defaultLanguageId = $template->default_language_id === null ? null : (int) $template->default_language_id;
        $tag = array_search($written->defaultLanguageId, $this->languages, true);
        $written->defaultLanguageTag = $tag === false ? null : (string) $tag;
    }

    private function writeLists(Template $template, ParsedWorkbook $workbook, ExistingTemplateContent $existing, WrittenContent $written): void
    {
        $stored = [];

        foreach ($existing->lists as $id => $list) {
            $stored[(string) $list->list_name] = $id;
        }

        $inserts = [];

        foreach ($workbook->choiceLists as $list) {
            $id = $stored[$list->listName] ?? null;

            if ($id === null) {
                $inserts[$list->listName] = [
                    'template_id' => $template->getKey(),
                    'list_name' => $list->listName,
                    'owners_may_add' => false,
                    'owners_may_hide' => false,
                    'extra_fields' => Canonical::encode($list->extraFields),
                    'created_at' => $this->now,
                    'updated_at' => $this->now,
                ];

                continue;
            }

            $written->listIds[$list->listName] = $id;
            $written->matchedListIds[$id] = true;
            $changes = [];

            if (! Canonical::same(Canonical::decode($existing->lists[$id]->extra_fields), $list->extraFields)) {
                $changes['extra_fields'] = Canonical::encode($list->extraFields);
            }

            if ($existing->lists[$id]->retired_at !== null) {
                $changes['retired_at'] = null;
                $written->introduce(OwnerCollision::CHOICE_LIST, $id);
            }

            if ($changes !== []) {
                $this->update('odk_choice_lists', $id, $changes);
                $this->report->count('lists_updated');
            }
        }

        if ($inserts === []) {
            return;
        }

        $this->database->table('odk_choice_lists')->insert(array_values($inserts));
        $this->report->count('lists_created', count($inserts));

        $created = $this->database->table('odk_choice_lists')
            ->where('template_id', $template->getKey())
            ->whereNull('owner_id')
            ->whereIn('list_name', array_map(strval(...), array_keys($inserts)))
            ->pluck('id', 'list_name');

        foreach ($created as $listName => $id) {
            $written->listIds[(string) $listName] = (int) $id;
            $written->introduce(OwnerCollision::CHOICE_LIST, (int) $id);
        }
    }

    private function writeChoices(ParsedWorkbook $workbook, ExistingTemplateContent $existing, WrittenContent $written): void
    {
        $storedByList = [];

        foreach ($existing->choices as $id => $choice) {
            $storedByList[(int) $choice->choice_list_id][$id] = $choice;
        }

        $inserts = [];
        $listsWithInserts = [];

        foreach ($workbook->choiceLists as $list) {
            $listId = $this->known($written->listIds, $list->listName);
            $stored = $storedByList[$listId] ?? [];
            $matches = ImportPlan::matchChoices($stored, $list->choices);

            foreach ($list->choices as $index => $choice) {
                $id = $matches[$index] ?? null;

                if ($id === null) {
                    $inserts[] = [
                        'choice_list_id' => $listId,
                        'name' => $choice->name,
                        'filter_key' => $choice->filterKey,
                        'position' => $choice->position,
                        'extra' => Canonical::encode($choice->extra),
                        'created_at' => $this->now,
                        'updated_at' => $this->now,
                    ];
                    $listsWithInserts[$listId] = true;
                    $written->addedChoices[$list->listName][] = $choice;

                    continue;
                }

                $this->choiceIds[self::choiceKey($listId, $choice->name, $choice->filterKey)] = $id;
                $written->matchedChoiceIds[$id] = true;
                $changes = $this->choiceChanges($stored[$id], $choice);

                if ($stored[$id]->retired_at !== null) {
                    $changes['retired_at'] = null;
                    $written->introduce(OwnerCollision::CHOICE, $id);
                } elseif (isset($changes['filter_key'])) {
                    $written->introduce(OwnerCollision::CHOICE, $id);
                }

                if ($changes !== []) {
                    $this->update('odk_choices', $id, $changes);
                    $this->report->count('choices_updated');
                }
            }
        }

        if ($inserts === []) {
            return;
        }

        foreach (array_chunk($inserts, self::ROWS_PER_INSERT) as $chunk) {
            $this->database->table('odk_choices')->insert($chunk);
        }

        $this->report->count('choices_created', count($inserts));

        $current = $this->database->table('odk_choices')
            ->whereIn('choice_list_id', array_keys($listsWithInserts))
            ->whereNull('owner_id')
            ->get(['id', 'choice_list_id', 'name', 'filter_key']);

        foreach ($current as $choice) {
            $key = self::choiceKey((int) $choice->choice_list_id, (string) $choice->name, (string) $choice->filter_key);

            if (! isset($this->choiceIds[$key]) && ! isset($existing->choices[(int) $choice->id])) {
                $this->choiceIds[$key] = (int) $choice->id;
                $written->introduce(OwnerCollision::CHOICE, (int) $choice->id);
            }
        }
    }

    /** @return array<string, mixed> */
    private function choiceChanges(stdClass $stored, ParsedChoice $choice): array
    {
        $changes = [];

        if ((int) $stored->position !== $choice->position) {
            $changes['position'] = $choice->position;
        }

        if ((string) $stored->filter_key !== $choice->filterKey) {
            $changes['filter_key'] = $choice->filterKey;
        }

        if (! Canonical::same(Canonical::decode($stored->extra), $choice->extra)) {
            $changes['extra'] = Canonical::encode($choice->extra);
        }

        return $changes;
    }

    private function writeModules(Template $template, ParsedWorkbook $workbook, ExistingTemplateContent $existing, WrittenContent $written): void
    {
        $stored = [];

        foreach ($existing->modules as $id => $module) {
            $stored[(string) $module->key] = $id;
        }

        $inserts = [];

        foreach ($workbook->modules as $module) {
            $id = $stored[$module->key] ?? null;

            if ($id === null) {
                // The workbook carries nothing about a module but its key, so the key is its first label.
                $inserts[$module->key] = [
                    'template_id' => $template->getKey(),
                    'key' => $module->key,
                    'label' => $module->key,
                    'position' => $module->position,
                    'is_optional' => false,
                    'is_replaceable' => false,
                    'created_at' => $this->now,
                    'updated_at' => $this->now,
                ];

                continue;
            }

            $written->moduleIds[$module->key] = $id;
            $written->matchedModuleIds[$id] = true;
            $changes = [];

            if ((int) $existing->modules[$id]->position !== $module->position) {
                $changes['position'] = $module->position;
            }

            if ($existing->modules[$id]->retired_at !== null) {
                $changes['retired_at'] = null;
                $written->introduce(OwnerCollision::MODULE, $id);
            }

            if ($changes !== []) {
                $this->update('odk_modules', $id, $changes);
                $this->report->count('modules_updated');
            }
        }

        if ($inserts !== []) {
            $this->database->table('odk_modules')->insert(array_values($inserts));
            $this->report->count('modules_created', count($inserts));

            $created = $this->database->table('odk_modules')
                ->where('template_id', $template->getKey())
                ->whereNull('owner_id')
                ->whereIn('key', array_map(strval(...), array_keys($inserts)))
                ->pluck('id', 'key');

            foreach ($created as $key => $id) {
                $written->moduleIds[(string) $key] = (int) $id;
                $written->introduce(OwnerCollision::MODULE, (int) $id);
            }
        }

        $this->writeVariants($workbook, $existing, $written);
    }

    /** Every module of the workbook has one template variant; a new one starts with its content hash. */
    private function writeVariants(ParsedWorkbook $workbook, ExistingTemplateContent $existing, WrittenContent $written): void
    {
        $inserts = [];

        foreach ($workbook->modules as $module) {
            $moduleId = $this->known($written->moduleIds, $module->key);
            $variant = $existing->variantOf($moduleId);

            if ($variant !== null) {
                $written->variantIds[$module->key] = (int) $variant->id;

                continue;
            }

            $inserts[$moduleId] = [
                'module_id' => $moduleId,
                'content_hash' => $module->contentHash,
                'created_at' => $this->now,
                'updated_at' => $this->now,
            ];
        }

        if ($inserts === []) {
            return;
        }

        $this->database->table('odk_module_variants')->insert(array_values($inserts));

        $created = $this->database->table('odk_module_variants')
            ->whereIn('module_id', array_keys($inserts))
            ->whereNull('owner_id')
            ->pluck('id', 'module_id');

        $keys = array_flip($written->moduleIds);

        foreach ($created as $moduleId => $id) {
            $written->variantIds[(string) $keys[(int) $moduleId]] = (int) $id;
        }
    }

    /** A question is found by its name among every template variant, so one that moved to another module keeps its id. */
    private function writeRows(ParsedWorkbook $workbook, ExistingTemplateContent $existing, WrittenContent $written): void
    {
        $stored = [];

        foreach ($existing->rows as $id => $row) {
            $stored[(string) $row->name] ??= $id;
        }

        $inserts = [];
        $variantsWithInserts = [];

        foreach ($workbook->modules as $module) {
            $variantId = $this->known($written->variantIds, $module->key);

            foreach ($module->rows as $row) {
                $desired = $this->rowAttributes($row, $variantId, $written);
                $id = $stored[$row->name] ?? null;

                if ($id === null) {
                    $inserts[] = [...$desired, 'extra' => Canonical::encode($row->extra), 'created_at' => $this->now, 'updated_at' => $this->now];
                    $variantsWithInserts[$variantId] = true;
                    $written->addedRows[$module->key][] = $row;

                    continue;
                }

                $written->rowIds[$row->name] = $id;
                $written->matchedRowIds[$id] = true;
                $changes = $this->rowChanges($existing->rows[$id], $desired, $row);

                if ($existing->rows[$id]->retired_at !== null) {
                    $changes['retired_at'] = null;
                    $written->introduce(OwnerCollision::QUESTION, $id);
                }

                if ($changes !== []) {
                    $this->update('odk_survey_rows', $id, $changes);
                    $this->report->count('rows_updated');
                }
            }
        }

        if ($inserts === []) {
            return;
        }

        foreach (array_chunk($inserts, self::ROWS_PER_INSERT) as $chunk) {
            $this->database->table('odk_survey_rows')->insert($chunk);
        }

        $this->report->count('rows_created', count($inserts));

        $current = $this->database->table('odk_survey_rows')
            ->whereIn('module_variant_id', array_keys($variantsWithInserts))
            ->get(['id', 'name']);

        foreach ($current as $row) {
            if (! isset($existing->rows[(int) $row->id])) {
                $written->rowIds[(string) $row->name] = (int) $row->id;
                $written->introduce(OwnerCollision::QUESTION, (int) $row->id);
            }
        }
    }

    /** @return array<string, int|string|null> Every column of a row but `extra`. */
    private function rowAttributes(ParsedSurveyRow $row, int $variantId, WrittenContent $written): array
    {
        $attributes = [
            'module_variant_id' => $variantId,
            'name' => $row->name,
            'type' => $row->type,
            'position' => $row->position,
            'path' => $row->path,
            'choice_list_id' => $row->listName === null ? null : $this->known($written->listIds, $row->listName),
            'attachment_name' => $row->attachmentName,
        ];

        foreach (ParsedSurveyRow::COLUMNS as $column) {
            $attributes[$column] = $row->columns[$column] ?? null;
        }

        return $attributes;
    }

    /**
     * @param  array<string, int|string|null>  $desired
     * @return array<string, mixed>
     */
    private function rowChanges(stdClass $stored, array $desired, ParsedSurveyRow $row): array
    {
        $changes = [];

        foreach ($desired as $column => $value) {
            $current = $stored->{$column};

            $same = match (true) {
                $current === null || $value === null => $current === $value,
                is_int($value) => (int) $current === $value,
                default => (string) $current === $value,
            };

            if (! $same) {
                $changes[$column] = $value;
            }
        }

        if (! Canonical::same(Canonical::decode($stored->extra), $row->extra)) {
            $changes['extra'] = Canonical::encode($row->extra);
        }

        return $changes;
    }

    /**
     * One text row per item, field and language. Template text of a surviving item whose cell is now blank,
     * or whose language column is gone, is deleted by id; an owner's own text for it stays and is reported.
     */
    private function writeTexts(ParsedWorkbook $workbook, ExistingTemplateContent $existing, WrittenContent $written): void
    {
        $stored = [];

        foreach ($existing->texts as $id => $text) {
            $stored["{$text->kind}:{$text->item_id}:{$text->field}:{$text->language_id}"] = $id;
        }

        $kept = [];
        $inserts = [];
        $changed = [];

        foreach ($this->itemsWithText($workbook, $written) as [$kind, $alias, $itemId, $texts]) {
            foreach ($texts as $text) {
                $languageId = $this->languageId($text->languageTag);
                $id = $stored["{$kind}:{$itemId}:{$text->field->value}:{$languageId}"] ?? null;

                if ($id === null) {
                    $inserts[] = [
                        'item_type' => $alias,
                        'item_id' => $itemId,
                        'field' => $text->field->value,
                        'language_id' => $languageId,
                        'text' => $text->text,
                        'created_at' => $this->now,
                        'updated_at' => $this->now,
                    ];

                    continue;
                }

                $kept[$id] = true;

                if ((string) $existing->texts[$id]->text !== $text->text) {
                    $changed[$id] = $text->text;
                }
            }
        }

        $removed = [];

        foreach ($existing->texts as $id => $text) {
            $survives = $text->kind === ExistingTemplateContent::ROW
                ? isset($written->matchedRowIds[(int) $text->item_id])
                : isset($written->matchedChoiceIds[(int) $text->item_id]);

            if ($survives && ! isset($kept[$id])) {
                $removed[] = $id;
                $this->reportSourceTextRemoved($existing, $text);
            }
        }

        foreach (array_chunk($removed, self::TEXTS_PER_INSERT) as $ids) {
            $this->database->table('odk_texts')->whereIn('id', $ids)->delete();
        }

        $this->updateTexts($changed);

        foreach (array_chunk($inserts, self::TEXTS_PER_INSERT) as $chunk) {
            $this->database->table('odk_texts')->insert($chunk);
        }

        $this->report->count('texts_updated', count($changed));
        $this->report->count('texts_removed', count($removed));
        $this->report->count('texts_created', count($inserts));
    }

    /**
     * Every row and choice of the workbook with its base id and its text.
     *
     * @return list<array{0: string, 1: string, 2: int, 3: list<ParsedText>}>
     */
    private function itemsWithText(ParsedWorkbook $workbook, WrittenContent $written): array
    {
        $items = [];
        $rowAlias = MorphAliases::aliasFor(SurveyRow::class);
        $choiceAlias = MorphAliases::aliasFor(Choice::class);

        foreach ($workbook->modules as $module) {
            foreach ($module->rows as $row) {
                $items[] = [ExistingTemplateContent::ROW, $rowAlias, $this->known($written->rowIds, $row->name), $row->texts];
            }
        }

        foreach ($workbook->choiceLists as $list) {
            $listId = $this->known($written->listIds, $list->listName);

            foreach ($list->choices as $choice) {
                $items[] = [ExistingTemplateContent::CHOICE, $choiceAlias, $this->known($this->choiceIds, self::choiceKey($listId, $choice->name, $choice->filterKey)), $choice->texts];
            }
        }

        return $items;
    }

    private function reportSourceTextRemoved(ExistingTemplateContent $existing, stdClass $text): void
    {
        $owners = ExistingTemplateContent::distinct($existing->ownerTexts["{$text->kind}:{$text->item_id}"][(string) $text->field] ?? []);

        if ($owners === []) {
            return;
        }

        $isRow = $text->kind === ExistingTemplateContent::ROW;
        $item = $isRow ? $existing->rows[(int) $text->item_id] : $existing->choices[(int) $text->item_id];
        $tag = array_search((int) $text->language_id, $this->languages, true);

        $this->report->add(IssueCode::SourceTextRemoved->issue($isRow ? 'survey' : 'choices', params: [
            'kind' => $isRow ? 'question' : 'choice',
            'name' => (string) $item->name,
            'field' => (string) $text->field,
            'tag' => $tag === false ? null : (string) $tag,
            'owners' => $owners,
        ]));
    }

    /**
     * A file the workbook names for the first time gets a definition with no source chosen: `file` with no
     * stored file. That is not an error; a build will need it linked.
     */
    private function writeAttachments(Template $template, ParsedWorkbook $workbook, ExistingTemplateContent $existing, WrittenContent $written): void
    {
        $stored = [];

        foreach ($existing->attachments as $attachment) {
            $stored[(string) $attachment->name] = $attachment;
        }

        $inserts = [];

        foreach ($workbook->attachments as $reference) {
            $written->referencedAttachments[$reference->name] = true;
            $attachment = $stored[$reference->name] ?? null;

            if ($attachment === null) {
                $inserts[] = [
                    'template_id' => $template->getKey(),
                    'name' => $reference->name,
                    'source' => AttachmentSource::File->value,
                    'created_at' => $this->now,
                    'updated_at' => $this->now,
                ];
            }

            if ($attachment === null || ! $attachment->linked) {
                $this->report->add(IssueCode::AttachmentUnlinked->issue(params: ['name' => $reference->name, 'referenced_by' => $reference->referencedBy]));
            }
        }

        if ($inserts !== []) {
            $this->database->table('odk_template_attachments')->insert($inserts);
            $this->report->count('attachments_created', count($inserts));
        }
    }

    /**
     * Changed template text, by id, in one statement per chunk: a revised workbook changes a label in every
     * language at once, and one statement per text would be most of the import's queries.
     *
     * @param  array<int, string>  $texts  Text id => its new text.
     */
    private function updateTexts(array $texts): void
    {
        foreach (array_chunk($texts, self::TEXTS_PER_UPDATE, preserve_keys: true) as $chunk) {
            $cases = [];

            foreach ($chunk as $id => $text) {
                array_push($cases, $id, $text);
            }

            $this->database->update(
                'update odk_texts set text = case id' . str_repeat(' when ? then ?', count($chunk)) . ' end, updated_at = ?'
                . ' where id in (' . implode(', ', array_fill(0, count($chunk), '?')) . ')',
                [...$cases, $this->now, ...array_keys($chunk)],
            );
        }
    }

    /** @param  array<string, mixed>  $changes */
    private function update(string $table, int $id, array $changes): void
    {
        $this->database->table($table)->where('id', $id)->update([...$changes, 'updated_at' => $this->now]);
    }

    private function languageId(string $tag): int
    {
        return $this->languages[$tag] ?? throw new LogicException('A language of the workbook is no longer installed.');
    }

    /**
     * @param  array<string, int>  $ids
     *
     * @throws LogicException when an id the write order guarantees is missing
     */
    private function known(array $ids, string $key): int
    {
        return $ids[$key] ?? throw new LogicException('The import lost track of a row it had just written.');
    }

    private static function choiceKey(int $listId, string $name, string $filterKey): string
    {
        return $listId . "\0" . $name . "\0" . $filterKey;
    }
}
