<?php

use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Schema;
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

/*
 * L53 / L74: the package runs without Model::unguard(). Every column is either fillable or declared here as
 * written by a named service (`N` in section 2.7 of the C2 design) or generated (`G`), so a column added to a
 * migration cannot go unclassified.
 */

$modelsAndTheColumnsTheyDoNotFill = [
    'Template' => [Template::class, ['owner_key', 'current_revision_id']],
    'TemplateRevision' => [TemplateRevision::class, ['imported_at']],
    'Module' => [Module::class, ['owner_key']],
    'ModuleVariant' => [ModuleVariant::class, ['owner_key']],
    'SurveyRow' => [SurveyRow::class, []],
    'TemplateAttachment' => [TemplateAttachment::class, []],
    'ChoiceList' => [ChoiceList::class, ['owner_key']],
    'Choice' => [Choice::class, ['owner_key']],
    'HiddenChoice' => [HiddenChoice::class, []],
    'Language' => [Language::class, []],
    'OwnerLanguage' => [OwnerLanguage::class, []],
    'Text' => [Text::class, ['owner_key']],
    'Form' => [Form::class, ['stale_since', 'stale_reason', 'last_polled_at', 'closed_at', 'draft_build_id', 'published_build_id']],
    'FormModule' => [FormModule::class, []],
    'FormBuild' => [FormBuild::class, ['schema', 'step', 'progress', 'deployed_at', 'published_at']],
    'Project' => [Project::class, ['owner_key', 'archived_at']],
    'AppUser' => [AppUser::class, ['token', 'revoked_at', 'shared_key']],
    'AppUserForm' => [AppUserForm::class, ['central_assigned_at']],
    'Operation' => [Operation::class, [
        'subject_type', 'subject_id', 'owner_id', 'parent_id', 'type', 'lock_kind', 'active_lock', 'status', 'step', 'attempts',
        'lock_version', 'counts', 'errors', 'context', 'failure_code', 'cause_key', 'requested_by', 'queued_at', 'started_at',
        'heartbeat_at', 'expires_at', 'finished_at', 'notified_at',
    ]],
    'Submission' => [Submission::class, ['revision', 'records_revision', 'host_revision']],
    'SubmissionAttachment' => [SubmissionAttachment::class, []],
    'DataTable' => [DataTable::class, ['owner_key']],
    'DataMapping' => [DataMapping::class, ['owner_key']],
    'Variable' => [Variable::class, ['owner_key']],
    'Record' => [Record::class, []],
    'EntityList' => [EntityList::class, ['owner_key', 'last_synced_at']],
    'Entity' => [Entity::class, ['central_version', 'pushed_at', 'deleted_at']],
];

dataset('models and the columns they do not fill', $modelsAndTheColumnsTheyDoNotFill);
dataset('models with fillable columns', Arr::except($modelsAndTheColumnsTheyDoNotFill, ['Operation']));

beforeEach(function () {
    expect(Model::isUnguarded())->toBeFalse();
});

it('accounts for every column as fillable or as written elsewhere', function (string $modelClass, array $notFillable) {
    $model = new $modelClass;

    $columns = array_values(array_diff(Schema::getColumnListing($model->getTable()), ['id', 'created_at', 'updated_at']));

    expect(array_intersect($model->getFillable(), $notFillable))->toBe([])
        ->and([...$model->getFillable(), ...$notFillable])->toEqualCanonicalizing($columns);
})->with('models and the columns they do not fill');

it('keeps the default guard and never fills a generated key', function (string $modelClass) {
    $model = new $modelClass;

    expect($model->getGuarded())->toBe(['*'])
        ->and($model->getFillable())->not->toContain('owner_key')
        ->and($model->getFillable())->not->toContain('shared_key');
})->with('models and the columns they do not fill');

it('creates a row from its fillable attributes alone', function (string $modelClass) {
    $model = new $modelClass;

    $created = $modelClass::create(Arr::only($modelClass::factory()->raw(), $model->getFillable()));

    expect($created->exists)->toBeTrue()
        ->and($modelClass::query()->whereKey($created->getKey())->exists())->toBeTrue();
})->with('models with fillable columns');

it('refuses to mass assign an operation', function () {
    $attributes = Operation::factory()->raw();

    expect(fn () => Operation::create($attributes))->toThrow(MassAssignmentException::class)
        ->and(Operation::query()->count())->toBe(0);
});

it('does not fill a column that a service owns', function () {
    $form = Form::factory()->create();

    $form->fill(['closed_at' => now(), 'stale_reason' => 'template_changed', 'title' => 'Renamed'])->save();

    expect($form->fresh())
        ->closed_at->toBeNull()
        ->stale_reason->toBeNull()
        ->title->toBe('Renamed');
});
