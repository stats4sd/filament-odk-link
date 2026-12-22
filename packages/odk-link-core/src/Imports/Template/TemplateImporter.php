<?php

namespace Stats4sd\OdkLink\Core\Imports\Template;

use Stats4sd\OdkLink\Core\Exceptions\ImportRefused;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueCode;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedWorkbook;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Support\TemplateLock;

/**
 * Applies a validated workbook to a template. Called by the import job inside `Operations::write()`, so
 * everything here is one transaction: it all happens, with the revision becoming current, or none of it does.
 *
 * The order is fixed. Lists come before rows because a row references its list; the sweep runs after every
 * upsert, children first; the forms follow the modules and are then marked; the revision becomes current last.
 */
final class TemplateImporter
{
    public function __construct(
        private TemplateLock $lock,
        private TemplateContentWriter $writer,
        private TemplateSweeper $sweeper,
        private DefaultDataStructures $dataStructures,
        private FormModuleSynchroniser $forms,
        private MarkFormsStale $stale,
    ) {}

    /** @throws ImportRefused carrying the issues, when the stored content refuses the workbook; the transaction must roll back */
    public function apply(Template $template, TemplateRevision $revision, ParsedWorkbook $workbook): TemplateImportReport
    {
        // Serialises with every other writer under the template, and with its deletion.
        $this->lock->exclusive($template);
        $template->refresh();

        $report = new TemplateImportReport;
        $existing = ExistingTemplateContent::load($template);

        $written = $this->writer->write($template, $workbook, $existing, $report);

        foreach (ImportPlan::possibleRenames($existing, $workbook, $written) as $rename) {
            $report->add($rename);
        }

        $this->sweeper->sweep($template, $existing, $written, $report);
        $this->writer->writeContentHashes($template, $workbook, $existing, $written);
        $this->dataStructures->apply($template, $workbook, $written, $report);
        $this->reportCollisions($template, $written, $report);

        $synced = $this->forms->sync($template);
        $report->count('forms_synced', count($synced->synced));
        $report->count('forms_skipped_inactive', count($synced->skippedInactive));

        // A hint, never a deploy. Every active owner's form when the template changed; otherwise only a form
        // that was given a module it lacked. Nothing for an import that changed nothing.
        $report->count('forms_marked', $this->stale->forForms($report->changed() ? $synced->synced : $synced->gained, MarkFormsStale::TEMPLATE_IMPORT));

        $this->makeCurrent($template, $revision);

        return $report;
    }

    /**
     * The one place a revision becomes current. Also used for an upload identical to the current revision,
     * which changes no content. Call it inside the import's transaction, holding the template lock.
     */
    public function makeCurrent(Template $template, TemplateRevision $revision): void
    {
        $revision->forceFill(['imported_at' => now()])->save();
        $template->forceFill(['current_revision_id' => $revision->getKey()])->save();
    }

    /** Only the collisions this run caused: a template item it created or brought back beside an owner's item. */
    private function reportCollisions(Template $template, WrittenContent $written, TemplateImportReport $report): void
    {
        if ($written->introduced === []) {
            return;
        }

        foreach (OwnerCollisions::of($template) as $collision) {
            if (isset($written->introduced[$collision->kind][$collision->templateItemId])) {
                $report->add(IssueCode::OwnerCollision->issue(params: [
                    'kind' => $collision->kind,
                    'name' => $collision->name,
                    'in' => $collision->in,
                    'owners' => $collision->ownerIds,
                ]));
            }
        }
    }
}
