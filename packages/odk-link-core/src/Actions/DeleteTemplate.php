<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Deletion\DeletionImpact;
use Stats4sd\OdkLink\Core\Deletion\StoredMedia;
use Stats4sd\OdkLink\Core\Deletion\TemplateContent;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\DeletionRefused;
use Stats4sd\OdkLink\Core\Models\Template;

/**
 * Deletes a template and everything that exists only as part of it: revisions, attachments, modules,
 * variants, survey rows, lists, choices, their text, its mappings, the data tables and variables nothing else
 * uses, its finished operations and the stored files. Refused while a form exists, while any owner has content under it and while an operation is active.
 *
 * Local only. C6 inserts the ODK Central step after the local checks and before the local delete.
 */
class DeleteTemplate
{
    public function __construct(private AccessGate $gate) {}

    /**
     * @return DeletionImpact What was removed.
     *
     * @throws AccessDenied when the gate refuses the actor
     * @throws DeletionRefused when a blocker remains; nothing is removed
     */
    public function handle(Actor $by, Template $template): DeletionImpact
    {
        $this->gate->authorize($by, Ability::TemplatesManage, Access::Change, $template);

        $database = $template->getConnection();

        return $database->transaction(function () use ($template, $database): DeletionImpact {
            // A form or a module being added waits on this lock and then fails on its foreign key.
            $database->table('odk_templates')->where('id', $template->getKey())->lockForUpdate()->first(['id']);

            $impact = $template->deletionImpact();

            if (! $impact->canDelete()) {
                throw DeletionRefused::because($impact);
            }

            $content = TemplateContent::of($template);
            // Read before the mappings go: they are what makes a table this template's own.
            $dataTableIds = $content->exclusiveDataTables()->pluck('id')->all();

            // The current revision is referenced by the template itself, which MySQL would refuse to break.
            $database->table('odk_templates')->where('id', $template->getKey())->update(['current_revision_id' => null]);

            StoredMedia::remove($content->media(), $database);

            // Children first: each statement only removes rows nothing left still references.
            $content->texts()->delete();
            $content->surveyRows()->delete();
            $content->variants()->delete();
            $content->modules()->delete();
            $content->attachments()->delete();
            $content->choices()->delete();
            $content->choiceLists()->delete();
            $content->dataMappings()->delete();
            $database->table('odk_variables')->whereIn('data_table_id', $dataTableIds)->delete();
            $database->table('odk_data_tables')->whereIn('id', $dataTableIds)->delete();
            $content->revisions()->delete();
            $content->operations()->delete();

            $template->delete();

            return $impact;
        });
    }
}
