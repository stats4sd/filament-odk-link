<?php

use Illuminate\Database\Eloquent\Model;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\AppUserForm;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\DataMapping;
use Stats4sd\OdkLink\Core\Models\DataTable;
use Stats4sd\OdkLink\Core\Models\Entity;
use Stats4sd\OdkLink\Core\Models\EntityList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\FormModule;
use Stats4sd\OdkLink\Core\Models\HiddenChoice;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\OwnerLanguage;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Models\Record;
use Stats4sd\OdkLink\Core\Models\Submission;
use Stats4sd\OdkLink\Core\Models\SubmissionAttachment;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Models\Variable;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;

/*
 * Every relation of section 3.3 of the C2 design, against the column the schema gives it. The expected
 * foreign key is written out here and used to build the rows, so a relation that names the wrong class or the
 * wrong column fails.
 */

function createRelated(string $relatedClass): Model
{
    return match ($relatedClass) {
        User::class => User::create(['name' => 'Wanjiru']),
        Project::class => Project::factory()->create(),
        default => $relatedClass::factory()->create(),
    };
}

it('resolves a parent through its foreign key', function (string $modelClass, string $relation, string $relatedClass, string $foreignKey) {
    $related = createRelated($relatedClass);

    $model = $modelClass::factory()->create([$foreignKey => $related->getKey()]);

    expect($model->fresh()->{$relation})->toBeInstanceOf($relatedClass)
        ->and($model->fresh()->{$relation}->is($related))->toBeTrue();
})->with([
    [Template::class, 'owner', Team::class, 'owner_id'],
    [Template::class, 'defaultLanguage', Language::class, 'default_language_id'],
    [Template::class, 'currentRevision', TemplateRevision::class, 'current_revision_id'],
    [TemplateRevision::class, 'template', Template::class, 'template_id'],
    [TemplateRevision::class, 'creator', User::class, 'created_by'],
    [Module::class, 'template', Template::class, 'template_id'],
    [Module::class, 'owner', Team::class, 'owner_id'],
    [ModuleVariant::class, 'module', Module::class, 'module_id'],
    [ModuleVariant::class, 'owner', Team::class, 'owner_id'],
    [SurveyRow::class, 'variant', ModuleVariant::class, 'module_variant_id'],
    [SurveyRow::class, 'choiceList', ChoiceList::class, 'choice_list_id'],
    [TemplateAttachment::class, 'template', Template::class, 'template_id'],
    [TemplateAttachment::class, 'choiceList', ChoiceList::class, 'choice_list_id'],
    [ChoiceList::class, 'template', Template::class, 'template_id'],
    [ChoiceList::class, 'owner', Team::class, 'owner_id'],
    [Choice::class, 'choiceList', ChoiceList::class, 'choice_list_id'],
    [Choice::class, 'owner', Team::class, 'owner_id'],
    [HiddenChoice::class, 'owner', Team::class, 'owner_id'],
    [HiddenChoice::class, 'choice', Choice::class, 'choice_id'],
    [OwnerLanguage::class, 'owner', Team::class, 'owner_id'],
    [OwnerLanguage::class, 'language', Language::class, 'language_id'],
    [Text::class, 'language', Language::class, 'language_id'],
    [Text::class, 'owner', Team::class, 'owner_id'],
    [Form::class, 'template', Template::class, 'template_id'],
    [Form::class, 'owner', Team::class, 'owner_id'],
    [Form::class, 'draftBuild', FormBuild::class, 'draft_build_id'],
    [Form::class, 'publishedBuild', FormBuild::class, 'published_build_id'],
    [FormModule::class, 'form', Form::class, 'form_id'],
    [FormModule::class, 'module', Module::class, 'module_id'],
    [FormBuild::class, 'form', Form::class, 'form_id'],
    [FormBuild::class, 'templateRevision', TemplateRevision::class, 'template_revision_id'],
    [FormBuild::class, 'requester', User::class, 'requested_by'],
    [Project::class, 'owner', Team::class, 'owner_id'],
    [AppUser::class, 'project', Project::class, 'project_id'],
    [AppUserForm::class, 'appUser', AppUser::class, 'app_user_id'],
    [AppUserForm::class, 'form', Form::class, 'form_id'],
    [Operation::class, 'owner', Team::class, 'owner_id'],
    [Operation::class, 'parent', Operation::class, 'parent_id'],
    [Operation::class, 'requester', User::class, 'requested_by'],
    [Submission::class, 'form', Form::class, 'form_id'],
    [Submission::class, 'build', FormBuild::class, 'form_build_id'],
    [SubmissionAttachment::class, 'submission', Submission::class, 'submission_id'],
    [DataTable::class, 'owner', Team::class, 'owner_id'],
    [DataMapping::class, 'template', Template::class, 'template_id'],
    [DataMapping::class, 'owner', Team::class, 'owner_id'],
    [DataMapping::class, 'dataTable', DataTable::class, 'data_table_id'],
    [Variable::class, 'dataTable', DataTable::class, 'data_table_id'],
    [Variable::class, 'owner', Team::class, 'owner_id'],
    [Variable::class, 'choiceList', ChoiceList::class, 'choice_list_id'],
    [Record::class, 'submission', Submission::class, 'submission_id'],
    [Record::class, 'owner', Team::class, 'owner_id'],
    [Record::class, 'dataTable', DataTable::class, 'data_table_id'],
    [Record::class, 'parent', Record::class, 'parent_id'],
    [EntityList::class, 'owner', Team::class, 'owner_id'],
    [Entity::class, 'entityList', EntityList::class, 'entity_list_id'],
    [Entity::class, 'owner', Team::class, 'owner_id'],
    [Entity::class, 'submission', Submission::class, 'submission_id'],
]);

it('resolves children through their foreign key', function (string $modelClass, string $relation, string $relatedClass, string $foreignKey) {
    $model = $modelClass::factory()->create();
    $relatedClass::factory()->create();

    $child = $relatedClass::factory()->create([$foreignKey => $model->getKey()]);

    expect($model->fresh()->{$relation})->toHaveCount(1)
        ->and($model->fresh()->{$relation}->first())->toBeInstanceOf($relatedClass)
        ->and($model->fresh()->{$relation}->first()->is($child))->toBeTrue();
})->with([
    [Template::class, 'revisions', TemplateRevision::class, 'template_id'],
    [Template::class, 'modules', Module::class, 'template_id'],
    [Template::class, 'choiceLists', ChoiceList::class, 'template_id'],
    [Template::class, 'attachments', TemplateAttachment::class, 'template_id'],
    [Template::class, 'forms', Form::class, 'template_id'],
    [Template::class, 'dataMappings', DataMapping::class, 'template_id'],
    [TemplateRevision::class, 'builds', FormBuild::class, 'template_revision_id'],
    [Module::class, 'variants', ModuleVariant::class, 'module_id'],
    [Module::class, 'formModules', FormModule::class, 'module_id'],
    [ModuleVariant::class, 'surveyRows', SurveyRow::class, 'module_variant_id'],
    [ChoiceList::class, 'choices', Choice::class, 'choice_list_id'],
    [Choice::class, 'hiddenBy', HiddenChoice::class, 'choice_id'],
    [Language::class, 'texts', Text::class, 'language_id'],
    [Language::class, 'ownerLanguages', OwnerLanguage::class, 'language_id'],
    [Form::class, 'formModules', FormModule::class, 'form_id'],
    [Form::class, 'builds', FormBuild::class, 'form_id'],
    [Form::class, 'submissions', Submission::class, 'form_id'],
    [FormBuild::class, 'submissions', Submission::class, 'form_build_id'],
    [Project::class, 'appUsers', AppUser::class, 'project_id'],
    [Operation::class, 'children', Operation::class, 'parent_id'],
    [Submission::class, 'attachments', SubmissionAttachment::class, 'submission_id'],
    [Submission::class, 'records', Record::class, 'submission_id'],
    [DataTable::class, 'variables', Variable::class, 'data_table_id'],
    [DataTable::class, 'mappings', DataMapping::class, 'data_table_id'],
    [DataTable::class, 'records', Record::class, 'data_table_id'],
    [Record::class, 'children', Record::class, 'parent_id'],
    [EntityList::class, 'entities', Entity::class, 'entity_list_id'],
]);

it('resolves the template variant of a module, not an owner\'s replacement', function () {
    $module = Module::factory()->replaceable()->create();
    ModuleVariant::factory()->replacementFor(Team::factory()->create())->create(['module_id' => $module->getKey()]);
    $templateVariant = ModuleVariant::factory()->create(['module_id' => $module->getKey()]);

    expect($module->templateVariant)->toBeInstanceOf(ModuleVariant::class)
        ->and($module->templateVariant->is($templateVariant))->toBeTrue()
        ->and($module->variants)->toHaveCount(2);
});

it('resolves the texts of a survey row and of a choice separately, and each text back to its item', function () {
    $row = SurveyRow::factory()->create();
    $choice = Choice::factory()->create();
    $rowText = Text::factory()->forItem($row)->label()->create();
    $choiceText = Text::factory()->forItem($choice)->hint()->create();

    expect($row->texts->modelKeys())->toBe([$rowText->getKey()])
        ->and($choice->texts->modelKeys())->toBe([$choiceText->getKey()])
        ->and($rowText->fresh()->item)->toBeInstanceOf(SurveyRow::class)
        ->and($rowText->fresh()->item->is($row))->toBeTrue()
        ->and($choiceText->fresh()->item)->toBeInstanceOf(Choice::class)
        ->and($choiceText->fresh()->item->is($choice))->toBeTrue();
});

it('resolves the operations of a template and of a form, and each operation back to its subject', function (string $subjectClass, OperationType $type) {
    $subject = $subjectClass::factory()->create();
    Operation::factory()->create();

    $operation = Operation::factory()->forSubject($subject, $type)->create();

    expect($subject->operations->modelKeys())->toBe([$operation->getKey()])
        ->and($operation->fresh()->subject)->toBeInstanceOf($subjectClass)
        ->and($operation->fresh()->subject->is($subject))->toBeTrue();
})->with([
    'template' => [Template::class, OperationType::TemplateImport],
    'form' => [Form::class, OperationType::Pull],
]);

it('resolves the forms an app user may submit to, with the time Central confirmed each', function () {
    $access = AppUserForm::factory()->assigned()->create();
    AppUserForm::factory()->create();

    $forms = $access->appUser->forms;

    expect($forms->modelKeys())->toBe([$access->form_id])
        ->and($forms->first())->toBeInstanceOf(Form::class)
        ->and($forms->first()->pivot->central_assigned_at)->not->toBeNull();
});
