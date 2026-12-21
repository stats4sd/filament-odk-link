<?php

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Stats4sd\OdkLink\Core\Enums\TextField;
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
use Stats4sd\OdkLink\Core\Operations\OperationSubject;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Stats4sd\OdkLink\Core\Support\OdkLinkStorage;
use Stats4sd\OdkLink\Core\Tests\Models\Note;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;

/*
 * L82: stored polymorphic types are stable aliases, and the host's own models never enter the morph map.
 */

afterEach(function () {
    Relation::requireMorphMap(false);
});

dataset('models with stored files', [
    'a template revision workbook' => ['odk_template_revision', fn () => TemplateRevision::factory()->create(), TemplateRevision::WORKBOOK_COLLECTION],
    'a template attachment file' => ['odk_template_attachment', fn () => TemplateAttachment::factory()->create(), TemplateAttachment::FILE_COLLECTION],
    'a form build workbook' => ['odk_form_build', fn () => FormBuild::factory()->create(), FormBuild::WORKBOOK_COLLECTION],
    'a form build attachment' => ['odk_form_build', fn () => FormBuild::factory()->create(), FormBuild::ATTACHMENTS_COLLECTION],
    'an operation input' => ['odk_operation', fn () => Operation::factory()->create(), Operation::INPUT_COLLECTION],
    'a submission attachment file' => ['odk_submission_attachment', fn () => SubmissionAttachment::factory()->create(), SubmissionAttachment::FILE_COLLECTION],
]);

it('keeps the alias of every model as it is: a rename here is a data migration', function () {
    expect(MorphAliases::MAP)->toBe([
        'odk_language' => Language::class,
        'odk_template' => Template::class,
        'odk_template_revision' => TemplateRevision::class,
        'odk_module' => Module::class,
        'odk_module_variant' => ModuleVariant::class,
        'odk_choice_list' => ChoiceList::class,
        'odk_choice' => Choice::class,
        'odk_hidden_choice' => HiddenChoice::class,
        'odk_entity_list' => EntityList::class,
        'odk_template_attachment' => TemplateAttachment::class,
        'odk_survey_row' => SurveyRow::class,
        'odk_owner_language' => OwnerLanguage::class,
        'odk_text' => Text::class,
        'odk_form' => Form::class,
        'odk_form_module' => FormModule::class,
        'odk_form_build' => FormBuild::class,
        'odk_project' => Project::class,
        'odk_app_user' => AppUser::class,
        'odk_app_user_form' => AppUserForm::class,
        'odk_operation' => Operation::class,
        'odk_submission' => Submission::class,
        'odk_submission_attachment' => SubmissionAttachment::class,
        'odk_data_table' => DataTable::class,
        'odk_data_mapping' => DataMapping::class,
        'odk_variable' => Variable::class,
        'odk_record' => Record::class,
        'odk_entity' => Entity::class,
    ]);
});

it('gives each model its alias as morph class: its table name in the singular', function (string $alias, string $modelClass) {
    $model = new $modelClass;

    expect($model->getMorphClass())->toBe($alias)
        ->and($alias)->toBe(Str::singular($model->getTable()))
        ->and(Relation::getMorphedModel($alias))->toBe($modelClass);
})->with(fn () => collect(MorphAliases::MAP)->map(fn (string $modelClass, string $alias) => [$alias, $modelClass])->all());

it('leaves the morph class of the host owner model alone', function () {
    $team = Team::factory()->create();

    $note = $team->notes()->create(['body' => 'Visited in March.']);

    expect((new Team)->getMorphClass())->toBe(Team::class)
        ->and(Relation::morphMap())->not->toContain(Team::class)
        ->and(DB::table('notes')->where('id', $note->getKey())->value('notable_type'))->toBe(Team::class)
        ->and(Note::query()->findOrFail($note->getKey())->notable->is($team))->toBeTrue();
});

it('does not require a morph map of the host', function () {
    expect(Relation::requiresMorphMap())->toBeFalse();
});

it('stores a text under the alias of its survey row or choice', function () {
    Relation::requireMorphMap();
    $row = SurveyRow::factory()->create();
    $choice = Choice::factory()->create();
    $language = Language::factory()->create();

    $rowText = $row->texts()->create(['field' => TextField::Label, 'language_id' => $language->getKey(), 'text' => 'How old are you?']);
    $choiceText = $choice->texts()->create(['field' => TextField::Label, 'language_id' => $language->getKey(), 'text' => 'Yes']);

    expect(DB::table('odk_texts')->where('id', $rowText->getKey())->value('item_type'))->toBe('odk_survey_row')
        ->and(DB::table('odk_texts')->where('id', $choiceText->getKey())->value('item_type'))->toBe('odk_choice')
        ->and($rowText->fresh()->item->is($row))->toBeTrue()
        ->and($choiceText->fresh()->item->is($choice))->toBeTrue();
});

it('stores a file under the alias of its model, on the package disk', function (string $alias, Closure $createModel, string $collection) {
    Storage::fake(OdkLinkStorage::disk());
    Relation::requireMorphMap();
    $model = $createModel();

    $media = $model->addMediaFromString('synthetic file content')->usingFileName('upload.bin')->toMediaCollection($collection);

    expect(DB::table('media')->where('id', $media->getKey())->value('model_type'))->toBe($alias)
        ->and($media->disk)->toBe(OdkLinkStorage::disk())
        ->and($media->disk)->not->toBe('public')
        ->and($model->fresh()->getFirstMedia($collection)->is($media))->toBeTrue();
})->with('models with stored files');

it('stores an operation subject under its alias, and the owner under the literal odk_owner', function (string $subjectType, Closure $createSubject, OperationType $type) {
    Relation::requireMorphMap();
    $subject = $createSubject();

    $operation = Operation::factory()->forSubject($subject, $type)->create();

    expect(DB::table('odk_operations')->where('id', $operation->getKey())->value('subject_type'))->toBe($subjectType)
        ->and($operation->fresh()->subject->is($subject))->toBeTrue();
})->with([
    'a template' => ['odk_template', fn () => Template::factory()->create(), OperationType::TemplateImport],
    'a form' => ['odk_form', fn () => Form::factory()->create(), OperationType::Deploy],
    'an entity list' => ['odk_entity_list', fn () => EntityList::factory()->create(), OperationType::EntityListSync],
    'the owner' => ['odk_owner', fn () => Team::factory()->create(), OperationType::Archive],
]);

it('eager loads the subjects of operations on package models and on owners together', function () {
    Relation::requireMorphMap();
    $form = Form::factory()->create();
    $team = Team::factory()->create();
    $deploy = Operation::factory()->forSubject($form, OperationType::Deploy)->create();
    $archive = Operation::factory()->forSubject($team, OperationType::Archive)->create();

    $operations = Operation::query()->with('subject')->orderBy('id')->get();

    expect($operations->modelKeys())->toBe([$deploy->getKey(), $archive->getKey()])
        ->and($operations[0]->subject)->toBeInstanceOf(Form::class)
        ->and($operations[0]->subject->is($form))->toBeTrue()
        ->and($operations[1]->subject)->toBeInstanceOf(Team::class)
        ->and($operations[1]->subject->is($team))->toBeTrue();
});

it('names an operation subject by alias without asking the model for its morph class', function () {
    $template = Template::factory()->create();
    $team = Team::factory()->create();

    expect(OperationSubject::of($template))->toBe(['odk_template', $template->getKey()])
        ->and(OperationSubject::of($team))->toBe(['odk_owner', $team->getKey()]);
});

it('refuses an operation subject that is neither a package model nor the owner', function () {
    $user = User::create(['name' => 'Wanjiru']);

    expect(fn () => OperationSubject::of($user))->toThrow(InvalidArgumentException::class, 'must be an ODK Link model or the configured owner');
});

it('refuses an operation subject that has not been saved', function () {
    expect(fn () => OperationSubject::of(new Template))->toThrow(InvalidArgumentException::class, 'must be a saved row');
});
