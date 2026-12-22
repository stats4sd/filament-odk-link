<?php

namespace Stats4sd\OdkLink\Core\Imports\Template;

use Illuminate\Database\Connection;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueCode;
use Stats4sd\OdkLink\Core\Models\Template;
use stdClass;

/**
 * Removes or retires the base content that left the workbook.
 *
 * Its candidates are the base rows loaded before the import wrote that the writer did not match. Every
 * statement is `WHERE id IN (…)` over those ids: no query here can name a row with an owner, a row under an
 * owner's module, variant or list, or a row of another template. Template text is deleted by its own id,
 * never by the id of its item, so an owner's text cannot go even when its item does.
 *
 * A base row that owner content depends on is retired (`retired_at`), not removed, and stays retired until
 * the dependants are gone. The dependant check is backed by the schema: every reference from owner content
 * that a foreign key can express is RESTRICT, so a mistake here fails the statement and rolls the import
 * back; it cannot delete or orphan what an owner has.
 */
class TemplateSweeper
{
    private const int IDS_PER_STATEMENT = 1000;

    private Connection $database;

    private string $now;

    private TemplateImportReport $report;

    /** @var array<string, list<int>> `row:{id}` or `choice:{id}` => ids of its template text. */
    private array $textIds = [];

    public function sweep(Template $template, ExistingTemplateContent $existing, WrittenContent $written, TemplateImportReport $report): void
    {
        $this->database = $template->getConnection();
        $this->now = now()->format('Y-m-d H:i:s');
        $this->report = $report;
        $this->textIds = [];

        foreach ($existing->texts as $id => $text) {
            $this->textIds["{$text->kind}:{$text->item_id}"][] = $id;
        }

        $retainedRows = $this->sweepRows($existing, $written);
        $this->sweepLists($existing, $written, $retainedRows);
        $this->sweepChoices($existing, $written);
        $this->sweepModules($existing, $written, $retainedRows);
        $this->sweepAttachments($existing, $written);
    }

    /**
     * A row whose name left the workbook goes, with its template text, unless an owner has text on it: then
     * it is retired and its template text stays, so the owner's wording still has its source.
     *
     * @return array<int, stdClass> The rows that stay retired, by id.
     */
    private function sweepRows(ExistingTemplateContent $existing, WrittenContent $written): array
    {
        $retained = [];
        $retire = [];
        $remove = [];

        foreach ($existing->rows as $id => $row) {
            if (isset($written->matchedRowIds[$id])) {
                continue;
            }

            $owners = $existing->textOwners(ExistingTemplateContent::ROW, $id);

            if ($owners === []) {
                $remove[] = $id;

                continue;
            }

            $retained[$id] = $row;

            if ($row->retired_at === null) {
                $retire[] = $id;
                $module = $existing->modules[(int) ($existing->variants[(int) $row->module_variant_id]->module_id ?? 0)] ?? null;
                $this->retained('question', (string) $row->name, (string) ($module->key ?? ''), $owners, 'survey');
            }
        }

        $this->removeTextOf(ExistingTemplateContent::ROW, $remove);
        $this->delete('odk_survey_rows', $remove);
        $this->retire('odk_survey_rows', $retire);
        $this->report->count('rows_removed', count($remove));
        $this->report->count('rows_retired', count($retire));

        return $retained;
    }

    /**
     * A list that left the workbook goes, with its template choices, only when nothing depends on it: no
     * owner choice in it, no choice an owner hides or has text on, no row outside the template's own that
     * uses it, no retired row that still names it, no attachment generated from it. Otherwise the list and
     * every template choice in it are retired and kept, so a question that still uses it still has choices.
     *
     * @param  array<int, stdClass>  $retainedRows
     */
    private function sweepLists(ExistingTemplateContent $existing, WrittenContent $written, array $retainedRows): void
    {
        $choicesByList = [];

        foreach ($existing->choices as $id => $choice) {
            $choicesByList[(int) $choice->choice_list_id][$id] = $choice;
        }

        $removeLists = [];
        $removeChoices = [];
        $retireLists = [];
        $retireChoices = [];

        foreach ($existing->lists as $listId => $list) {
            if (isset($written->matchedListIds[$listId])) {
                continue;
            }

            $choices = $choicesByList[$listId] ?? [];
            $owners = [...($existing->ownerChoicesIn[$listId] ?? []), ...($existing->ownerRowsUsing[$listId] ?? [])];
            $depended = isset($existing->ownerRowsUsing[$listId]);

            foreach (array_keys($choices) as $choiceId) {
                $owners = [...$owners, ...$existing->choiceDependants($choiceId)];
            }

            $depended = $depended
                || $owners !== []
                || array_any($retainedRows, fn (stdClass $row): bool => (int) $row->choice_list_id === $listId)
                || array_any($existing->attachments, fn (stdClass $attachment): bool => (int) $attachment->choice_list_id === $listId);

            if (! $depended) {
                $removeLists[] = $listId;
                $removeChoices = [...$removeChoices, ...array_keys($choices)];

                continue;
            }

            if ($list->retired_at === null) {
                $retireLists[] = $listId;
                $this->retained('choice_list', (string) $list->list_name, (string) $list->list_name, ExistingTemplateContent::distinct($owners), 'choices');
            }

            foreach ($choices as $choiceId => $choice) {
                if ($choice->retired_at === null) {
                    $retireChoices[] = $choiceId;
                }
            }
        }

        $this->removeTextOf(ExistingTemplateContent::CHOICE, $removeChoices);
        $this->delete('odk_choices', $removeChoices);
        $this->delete('odk_choice_lists', $removeLists);
        $this->retire('odk_choice_lists', $retireLists);
        $this->retire('odk_choices', $retireChoices);
        $this->report->count('lists_removed', count($removeLists));
        $this->report->count('lists_retired', count($retireLists));
        $this->report->count('choices_removed', count($removeChoices));
        $this->report->count('choices_retired', count($retireChoices));
    }

    /** A choice that left a list which is still in the workbook goes unless an owner hides it or has text on it. */
    private function sweepChoices(ExistingTemplateContent $existing, WrittenContent $written): void
    {
        $remove = [];
        $retire = [];

        foreach ($existing->choices as $id => $choice) {
            if (isset($written->matchedChoiceIds[$id]) || ! isset($written->matchedListIds[(int) $choice->choice_list_id])) {
                continue;
            }

            $owners = $existing->choiceDependants($id);

            if ($owners === []) {
                $remove[] = $id;

                continue;
            }

            if ($choice->retired_at === null) {
                $retire[] = $id;
                $this->retained('choice', (string) $choice->name, (string) $existing->lists[(int) $choice->choice_list_id]->list_name, $owners, 'choices');
            }
        }

        $this->removeTextOf(ExistingTemplateContent::CHOICE, $remove);
        $this->delete('odk_choices', $remove);
        $this->retire('odk_choices', $retire);
        $this->report->count('choices_removed', count($remove));
        $this->report->count('choices_retired', count($retire));
    }

    /**
     * A module whose key left the workbook goes, with its template variant, only when no form selects it, no
     * owner has a replacement of it and none of its rows was retained. Otherwise it is retired: its settings
     * and every form's selection of it stay, so a module that comes back returns as it was.
     *
     * @param  array<int, stdClass>  $retainedRows
     */
    private function sweepModules(ExistingTemplateContent $existing, WrittenContent $written, array $retainedRows): void
    {
        $removeModules = [];
        $removeVariants = [];
        $retire = [];

        foreach ($existing->modules as $moduleId => $module) {
            if (isset($written->matchedModuleIds[$moduleId])) {
                continue;
            }

            $variant = $existing->variantOf($moduleId);
            $owners = ExistingTemplateContent::distinct([...($existing->formOwnersOf[$moduleId] ?? []), ...($existing->ownerVariantsOf[$moduleId] ?? [])]);
            $hasRetainedRow = $variant !== null && array_any($retainedRows, fn (stdClass $row): bool => (int) $row->module_variant_id === (int) $variant->id);

            if ($owners === [] && ! $hasRetainedRow) {
                $removeModules[] = $moduleId;

                if ($variant !== null) {
                    $removeVariants[] = (int) $variant->id;
                }

                continue;
            }

            if ($module->retired_at === null) {
                $retire[] = $moduleId;
                $this->retained('module', (string) $module->key, (string) $module->key, $owners, 'survey');
            }
        }

        $this->delete('odk_module_variants', $removeVariants);
        $this->delete('odk_modules', $removeModules);
        $this->retire('odk_modules', $retire);
        $this->report->count('modules_removed', count($removeModules));
        $this->report->count('modules_retired', count($retire));
    }

    /**
     * A definition nothing refers to any more goes when no source was ever chosen for it. A linked one is
     * kept and reported: a build resolves only the attachments its rows refer to, so it blocks nothing.
     */
    private function sweepAttachments(ExistingTemplateContent $existing, WrittenContent $written): void
    {
        $remove = [];

        foreach ($existing->attachments as $id => $attachment) {
            if (isset($written->referencedAttachments[(string) $attachment->name])) {
                continue;
            }

            if ($attachment->linked) {
                $this->report->add(IssueCode::AttachmentUnreferenced->issue(params: ['name' => (string) $attachment->name]));

                continue;
            }

            $remove[] = $id;
        }

        $this->delete('odk_template_attachments', $remove);
        $this->report->count('attachments_removed', count($remove));
    }

    /**
     * @param  list<int>  $itemIds
     */
    private function removeTextOf(string $kind, array $itemIds): void
    {
        $textIds = [];

        foreach ($itemIds as $itemId) {
            $textIds = [...$textIds, ...($this->textIds["{$kind}:{$itemId}"] ?? [])];
        }

        $this->delete('odk_texts', $textIds);
        $this->report->count('texts_removed', count($textIds));
    }

    /** @param  list<int>  $owners */
    private function retained(string $kind, string $name, string $in, array $owners, string $sheet): void
    {
        $this->report->add(IssueCode::ContentRetained->issue($sheet, params: ['kind' => $kind, 'name' => $name, 'in' => $in, 'owners' => $owners]));
    }

    /** @param  list<int>  $ids */
    private function delete(string $table, array $ids): void
    {
        foreach (array_chunk($ids, self::IDS_PER_STATEMENT) as $chunk) {
            $this->database->table($table)->whereIn('id', $chunk)->delete();
        }
    }

    /** @param  list<int>  $ids */
    private function retire(string $table, array $ids): void
    {
        foreach (array_chunk($ids, self::IDS_PER_STATEMENT) as $chunk) {
            $this->database->table($table)->whereIn('id', $chunk)->update(['retired_at' => $this->now, 'updated_at' => $this->now]);
        }
    }
}
