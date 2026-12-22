<?php

namespace Stats4sd\OdkLink\Core\Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\AppUserForm;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\DataMapping;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\FormModule;
use Stats4sd\OdkLink\Core\Models\HiddenChoice;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Models\Variable;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

/** Realistic content for the deletion tests: a template as an import leaves it, and a team's form on it. */
class DeletionScenarios
{
    /**
     * A shared template with two revisions (one current, with its workbook), a file attachment, a list
     * attachment, a module of two questions with text, a list of two choices with text, a mapping, a variable
     * that points at the list, and a finished import with its input file.
     */
    public static function importedTemplate(): Template
    {
        $template = Template::factory()->create();

        TemplateRevision::factory()->create(['template_id' => $template->id]);
        $current = TemplateRevision::factory()->imported()->create(['template_id' => $template->id]);
        StoredFiles::store($current, TemplateRevision::WORKBOOK_COLLECTION);
        $template->forceFill(['current_revision_id' => $current->id])->save();

        $list = ChoiceList::factory()->create(['template_id' => $template->id]);

        foreach (Choice::factory()->count(2)->create(['choice_list_id' => $list->id]) as $choice) {
            Text::factory()->forItem($choice)->create();
        }

        $variant = ModuleVariant::factory()->create(['module_id' => Module::factory()->create(['template_id' => $template->id])->id]);
        Text::factory()->forItem(SurveyRow::factory()->create(['module_variant_id' => $variant->id]))->create();
        Text::factory()->forItem(SurveyRow::factory()->select($list)->create(['module_variant_id' => $variant->id]))->create();

        StoredFiles::store(TemplateAttachment::factory()->file()->create(['template_id' => $template->id]), TemplateAttachment::FILE_COLLECTION, 'villages.csv');
        TemplateAttachment::factory()->fromChoiceList($list)->create(['template_id' => $template->id]);

        $mapping = DataMapping::factory()->create(['template_id' => $template->id]);
        Variable::factory()->create(['data_table_id' => $mapping->data_table_id, 'choice_list_id' => $list->id]);

        StoredFiles::store(Operation::factory()->forSubject($template, OperationType::TemplateImport)->succeeded()->create(), Operation::INPUT_COLLECTION);

        return $template;
    }

    /**
     * A team's form on the template with every kind of content an owner can have under it: a module of its
     * own, a replacement of a template module, a list of its own, a choice added to a template list, a hidden
     * template choice, its own wording of a template question, a mapping override, a draft build with its
     * workbook, an app-user assignment and a finished deploy with its input file.
     */
    public static function teamFormOn(Template $template, Team $team): Form
    {
        $form = Form::factory()->ownedBy($team)->create(['template_id' => $template->id]);
        $templateModule = Module::query()->where('template_id', $template->id)->whereNull('owner_id')->firstOrFail();
        $templateList = ChoiceList::query()->where('template_id', $template->id)->whereNull('owner_id')->firstOrFail();
        $templateRow = SurveyRow::query()->where('module_variant_id', $templateModule->templateVariant->id)->firstOrFail();

        FormModule::factory()->create(['form_id' => $form->id, 'module_id' => $templateModule->id]);

        $ownModule = Module::factory()->ownedBy($team)->create(['template_id' => $template->id]);
        FormModule::factory()->create(['form_id' => $form->id, 'module_id' => $ownModule->id]);
        $ownList = ChoiceList::factory()->ownedBy($team)->create(['template_id' => $template->id]);
        Text::factory()->forItem(Choice::factory()->create(['choice_list_id' => $ownList->id]))->create();
        $ownVariant = ModuleVariant::factory()->create(['module_id' => $ownModule->id]);
        Text::factory()->forItem(SurveyRow::factory()->select($ownList)->create(['module_variant_id' => $ownVariant->id]))->create();

        $replacement = ModuleVariant::factory()->replacementFor($team)->create(['module_id' => $templateModule->id]);
        Text::factory()->forItem(SurveyRow::factory()->create(['module_variant_id' => $replacement->id]))->ownedBy($team)->create();

        Text::factory()->forItem(Choice::factory()->ownedBy($team)->create(['choice_list_id' => $templateList->id]))->ownedBy($team)->create();
        HiddenChoice::factory()->create(['owner_id' => $team->id, 'choice_id' => $templateList->choices()->whereNull('owner_id')->firstOrFail()->id]);
        Text::factory()->forItem($templateRow)->ownedBy($team)->create();

        DataMapping::factory()->ownedBy($team)->override()->create(['template_id' => $template->id]);

        $build = FormBuild::factory()->deployed()->create(['form_id' => $form->id, 'template_revision_id' => $template->current_revision_id]);
        StoredFiles::store($build, FormBuild::WORKBOOK_COLLECTION);
        StoredFiles::store($build, FormBuild::ATTACHMENTS_COLLECTION, 'villages.csv');
        $form->forceFill(['draft_build_id' => $build->id])->save();

        $project = Project::factory()->ownedBy($team)->create();
        AppUserForm::factory()->create(['form_id' => $form->id, 'app_user_id' => AppUser::factory()->create(['project_id' => $project->id])->id]);

        StoredFiles::store(Operation::factory()->forSubject($form, OperationType::Deploy)->succeeded()->create(), Operation::INPUT_COLLECTION);

        return $form;
    }

    /**
     * The number of rows in every package table, plus the media rows and the files on the package disk.
     *
     * @return array<string, int>
     */
    public static function counts(): array
    {
        $counts = [];

        foreach ([...odkTables(), 'media', 'teams'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        $counts['files'] = count(Storage::disk('local')->allFiles());

        return $counts;
    }

    /**
     * Polymorphic rows whose owning row is gone. No foreign key guards these: only the delete actions and the
     * import do.
     *
     * @return array{texts: int, media: int, operations: int}
     */
    public static function orphans(): array
    {
        return [
            'texts' => DB::table('odk_texts')
                ->where(fn ($query) => $query
                    ->where(fn ($query) => $query->where('item_type', 'odk_survey_row')->whereNotIn('item_id', DB::table('odk_survey_rows')->select('id')))
                    ->orWhere(fn ($query) => $query->where('item_type', 'odk_choice')->whereNotIn('item_id', DB::table('odk_choices')->select('id'))))
                ->count(),
            'media' => DB::table('media')
                ->where(fn ($query) => $query
                    ->where(fn ($query) => $query->where('model_type', 'odk_template_revision')->whereNotIn('model_id', DB::table('odk_template_revisions')->select('id')))
                    ->orWhere(fn ($query) => $query->where('model_type', 'odk_template_attachment')->whereNotIn('model_id', DB::table('odk_template_attachments')->select('id')))
                    ->orWhere(fn ($query) => $query->where('model_type', 'odk_form_build')->whereNotIn('model_id', DB::table('odk_form_builds')->select('id')))
                    ->orWhere(fn ($query) => $query->where('model_type', 'odk_operation')->whereNotIn('model_id', DB::table('odk_operations')->select('id'))))
                ->count(),
            'operations' => DB::table('odk_operations')
                ->where(fn ($query) => $query
                    ->where(fn ($query) => $query->where('subject_type', 'odk_template')->whereNotIn('subject_id', DB::table('odk_templates')->select('id')))
                    ->orWhere(fn ($query) => $query->where('subject_type', 'odk_form')->whereNotIn('subject_id', DB::table('odk_forms')->select('id'))))
                ->count(),
        ];
    }
}
