<?php

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\UniqueConstraintViolationException;
use Stats4sd\OdkLink\Core\Enums\AppUserScope;
use Stats4sd\OdkLink\Core\Enums\AttachmentSource;
use Stats4sd\OdkLink\Core\Enums\EntityListDelivery;
use Stats4sd\OdkLink\Core\Enums\EntityOrigin;
use Stats4sd\OdkLink\Core\Enums\ManagedBy;
use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\AppUserForm;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\DataMapping;
use Stats4sd\OdkLink\Core\Models\Entity;
use Stats4sd\OdkLink\Core\Models\EntityList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\FormModule;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Models\Record;
use Stats4sd\OdkLink\Core\Models\Submission;
use Stats4sd\OdkLink\Core\Models\SubmissionAttachment;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;
use Stats4sd\OdkLink\Core\Models\Variable;
use Stats4sd\OdkLink\Core\Operations\LockKind;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

/*
 * The factories are the fixtures of every later milestone. Each state must build a row the schema accepts,
 * with the foreign keys and the operation check constraint enforced.
 */

it('resolves a factory for every model without the suite\'s name guesser', function (string $modelClass) {
    Factory::guessFactoryNamesUsing(fn (string $modelName) => 'Factories\\Missing\\' . class_basename($modelName));

    expect($modelClass::factory()->create()->exists)->toBeTrue()
        ->and($modelClass::factory()->modelName())->toBe($modelClass);
})->with(fn () => array_values(MorphAliases::MAP));

it('builds two default rows of a model side by side', function (string $modelClass) {
    $rows = $modelClass::factory()->count(2)->create();

    expect($rows)->toHaveCount(2);
})->with(fn () => array_values(MorphAliases::MAP));

it('builds a valid row in each state', function (Closure $factory) {
    expect($factory()->create()->exists)->toBeTrue();
})->with([
    'Template withdrawn' => [fn () => Template::factory()->withdrawn()],
    'TemplateRevision imported' => [fn () => TemplateRevision::factory()->imported()],
    'TemplateRevision failed' => [fn () => TemplateRevision::factory()->failed()],
    'Module optional, replaceable, owned, retired' => [fn () => Module::factory()->optional()->replaceable()->ownedBy(Team::factory()->create())->retired()],
    'ModuleVariant hostManaged' => [fn () => ModuleVariant::factory()->hostManaged()],
    'ModuleVariant teamManaged' => [fn () => ModuleVariant::factory()->teamManaged()],
    'SurveyRow select' => [fn () => SurveyRow::factory()->select(ChoiceList::factory()->create())],
    'SurveyRow group' => [fn () => SurveyRow::factory()->group()],
    'SurveyRow repeat' => [fn () => SurveyRow::factory()->repeat()],
    'SurveyRow closing' => [fn () => SurveyRow::factory()->closing('household')],
    'SurveyRow retired' => [fn () => SurveyRow::factory()->retired()],
    'ChoiceList ownersMayAdd, ownersMayHide, owned, retired' => [fn () => ChoiceList::factory()->ownersMayAdd()->ownersMayHide()->ownedBy(Team::factory()->create())->retired()],
    'Choice owned, filtered, retired' => [fn () => Choice::factory()->ownedBy(Team::factory()->create())->filtered('kenya')->retired()],
    'Language tag' => [fn () => Language::factory()->tag('fr-SN')],
    'Form stale' => [fn () => Form::factory()->stale()],
    'Form closed' => [fn () => Form::factory()->closed()],
    'FormModule excluded' => [fn () => FormModule::factory()->excluded()],
    'FormBuild built' => [fn () => FormBuild::factory()->built()],
    'FormBuild uploaded' => [fn () => FormBuild::factory()->uploaded()],
    'FormBuild deployed' => [fn () => FormBuild::factory()->deployed()],
    'FormBuild published' => [fn () => FormBuild::factory()->published()],
    'Project provisioned, archived' => [fn () => Project::factory()->provisioned()->archived()],
    'AppUser enumerator, revoked' => [fn () => AppUser::factory()->enumerator()->revoked()],
    'AppUserForm assigned' => [fn () => AppUserForm::factory()->assigned()],
    'Submission unmatched' => [fn () => Submission::factory()->unmatched()],
    'Submission rejected' => [fn () => Submission::factory()->rejected()],
    'Submission edited' => [fn () => Submission::factory()->edited()],
    'SubmissionAttachment fetched' => [fn () => SubmissionAttachment::factory()->fetched()],
    'SubmissionAttachment missing' => [fn () => SubmissionAttachment::factory()->missing()],
    'DataMapping root, override' => [fn () => DataMapping::factory()->root()->override()],
    'DataMapping repeat' => [fn () => DataMapping::factory()->repeat('/household/members')],
    'Variable select, owned, retired' => [fn () => Variable::factory()->select(ChoiceList::factory()->create())->ownedBy(Team::factory()->create())->retired()],
    'Record root' => [fn () => Record::factory()->root()],
    'Entity pushed' => [fn () => Entity::factory()->pushed()],
    'Entity pendingDeletion' => [fn () => Entity::factory()->pendingDeletion()],
    'Entity fromSubmission without a submission' => [fn () => Entity::factory()->fromSubmission()],
]);

it('builds an owner\'s replacement variant beside the template variant', function () {
    $owner = Team::factory()->create();
    $templateVariant = ModuleVariant::factory()->create();

    $replacement = ModuleVariant::factory()->replacementFor($owner)->create(['module_id' => $templateVariant->module_id]);

    expect($replacement)
        ->owner_id->toBe($owner->getKey())
        ->managed_by->toBe(ManagedBy::Team)
        ->base_content_hash->not->toBeNull();
});

it('builds an attachment from each source', function () {
    $fromFile = TemplateAttachment::factory()->file()->create();
    $fromChoiceList = TemplateAttachment::factory()->fromChoiceList()->create();
    $fromEntityList = TemplateAttachment::factory()->fromEntityList('farms')->create();

    expect($fromFile->source)->toBe(AttachmentSource::File)
        ->and($fromChoiceList->source)->toBe(AttachmentSource::ChoiceList)
        ->and($fromChoiceList->choiceList->template_id)->toBe($fromChoiceList->template_id)
        ->and($fromEntityList)
        ->source->toBe(AttachmentSource::EntityList)
        ->entity_list_name->toBe('farms');
});

it('builds a form with a draft build and a published build of its own', function () {
    $form = Form::factory()->withDraft()->published()->create()->fresh();

    expect($form->draftBuild->form_id)->toBe($form->getKey())
        ->and($form->publishedBuild->form_id)->toBe($form->getKey())
        ->and($form->publishedBuild->published_at)->not->toBeNull()
        ->and($form->draftBuild->templateRevision->template_id)->toBe($form->template_id);
});

it('builds the platform project once only, and one shared credential per project', function () {
    $platformProject = Project::factory()->platform()->create();
    AppUser::factory()->shared()->create(['project_id' => $platformProject->getKey()]);

    expect($platformProject->owner_id)->toBeNull()
        ->and(fn () => Project::factory()->platform()->create())->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => AppUser::factory()->shared()->create(['project_id' => $platformProject->getKey()]))->toThrow(UniqueConstraintViolationException::class)
        ->and(AppUser::factory()->shared()->revoked()->create(['project_id' => $platformProject->getKey()])->scope)->toBe(AppUserScope::Owner);
});

it('gives an app user access to a form of the project\'s own owner', function () {
    $access = AppUserForm::factory()->create();

    expect($access->form->owner_id)->toBe($access->appUser->project->owner_id);
});

it('builds an operation in each state with its lock matching whether it has finished', function (string $state, OperationStatus $status, bool $holdsLock) {
    $operation = Operation::factory()->{$state}()->create()->fresh();

    expect($operation)
        ->status->toBe($status)
        ->lock_kind->toBe(LockKind::TemplateImport)
        ->active_lock->toBe($holdsLock ? LockKind::TemplateImport : null)
        ->and($operation->finished_at === null)->toBe($holdsLock);
})->with([
    'queued' => ['queued', OperationStatus::Queued, true],
    'running' => ['running', OperationStatus::Running, true],
    'succeeded' => ['succeeded', OperationStatus::Succeeded, false],
    'failed' => ['failed', OperationStatus::Failed, false],
    'expired' => ['expired', OperationStatus::Queued, true],
]);

it('takes the lock kind and the owner of an operation from its type and subject, whatever the order of the states', function () {
    $form = Form::factory()->create();

    $finishedPublish = Operation::factory()->succeeded()->forSubject($form, OperationType::Publish)->create()->fresh();
    $runningPull = Operation::factory()->forSubject($form, OperationType::Pull)->running()->create()->fresh();

    expect($finishedPublish)
        ->lock_kind->toBe(LockKind::FormBuild)
        ->active_lock->toBeNull()
        ->owner_id->toBe($form->owner_id)
        ->and($runningPull)
        ->lock_kind->toBe(LockKind::FormPull)
        ->active_lock->toBe(LockKind::FormPull);
});

it('matches a submission to the form of its build', function () {
    $build = FormBuild::factory()->published()->create();

    $submission = Submission::factory()->matched($build)->create();

    expect($submission)
        ->form_id->toBe($build->form_id)
        ->form_build_id->toBe($build->getKey())
        ->central_version->toBe($build->central_version);
});

it('builds a child record in the submission and for the owner of its parent', function () {
    $parent = Record::factory()->create();

    $child = Record::factory()->childOf($parent)->create();

    expect($child)
        ->submission_id->toBe($parent->submission_id)
        ->owner_id->toBe($parent->owner_id)
        ->parent_id->toBe($parent->getKey())
        ->and($child->source_path)->toStartWith('/repeat_');
});

it('builds an owned entity list delivered through Central, and an entity adopted from a submission', function () {
    $list = EntityList::factory()->ownedBy(Team::factory()->create())->central()->create();
    $submission = Submission::factory()->create();

    $entity = Entity::factory()->fromSubmission($submission)->create(['entity_list_id' => $list->getKey()]);

    expect($list->delivery)->toBe(EntityListDelivery::Central)
        ->and($entity)
        ->origin->toBe(EntityOrigin::Submission)
        ->submission_id->toBe($submission->getKey())
        ->owner_id->toBe($submission->form->owner_id);
});
