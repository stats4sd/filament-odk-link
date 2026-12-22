<?php

use Stats4sd\OdkLink\Core\Models\AppUser;
use Stats4sd\OdkLink\Core\Models\AppUserForm;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;
use Stats4sd\OdkLink\Core\Models\DataMapping;
use Stats4sd\OdkLink\Core\Models\DataTable;
use Stats4sd\OdkLink\Core\Models\Entity;
use Stats4sd\OdkLink\Core\Models\EntityList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\FormModule;
use Stats4sd\OdkLink\Core\Models\HiddenChoice;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\OwnerLanguage;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Models\Record;
use Stats4sd\OdkLink\Core\Models\Submission;
use Stats4sd\OdkLink\Core\Models\SubmissionAttachment;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;
use Stats4sd\OdkLink\Core\Models\Variable;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

/*
 * ownerId() is what the access gate (C2b) derives the owner from, so each model must answer with the owner
 * that governs the row. The template content models are covered by PrivateTemplateTest.
 */

it('makes every package model answer for its owner', function () {
    expect(array_values(MorphAliases::MAP))->each->toImplement(Owned::class);
});

it('reports the governing owner of a row', function (Closure $rowOf) {
    $owner = Team::factory()->create();

    $row = $rowOf($owner)->fresh();

    expect($row->ownerId())->toBe($owner->getKey());
})->with([
    'a revision of a private template' => [fn (Team $owner) => TemplateRevision::factory()->create(['template_id' => Template::factory()->ownedBy($owner)])],
    'an attachment of a private template' => [fn (Team $owner) => TemplateAttachment::factory()->create(['template_id' => Template::factory()->ownedBy($owner)])],
    'a mapping of a private template' => [fn (Team $owner) => DataMapping::factory()->create(['template_id' => Template::factory()->ownedBy($owner)])],
    'an owner\'s mapping in a shared template' => [fn (Team $owner) => DataMapping::factory()->ownedBy($owner)->create()],
    'a hidden choice' => [fn (Team $owner) => HiddenChoice::factory()->ownedBy($owner)->create()],
    'an owner language' => [fn (Team $owner) => OwnerLanguage::factory()->ownedBy($owner)->create()],
    'a form' => [fn (Team $owner) => Form::factory()->ownedBy($owner)->create()],
    'a module selection of a form' => [fn (Team $owner) => FormModule::factory()->create(['form_id' => Form::factory()->ownedBy($owner)])],
    'a build of a form' => [fn (Team $owner) => FormBuild::factory()->create(['form_id' => Form::factory()->ownedBy($owner)])],
    'a project' => [fn (Team $owner) => Project::factory()->ownedBy($owner)->create()],
    'an app user of a project' => [fn (Team $owner) => AppUser::factory()->create(['project_id' => Project::factory()->ownedBy($owner)])],
    'an app user\'s access to a form' => [fn (Team $owner) => AppUserForm::factory()->create(['form_id' => Form::factory()->ownedBy($owner)])],
    'an operation on a form' => [fn (Team $owner) => Operation::factory()->forSubject(Form::factory()->ownedBy($owner)->create(), OperationType::Deploy)->create()],
    'an operation on the owner' => [fn (Team $owner) => Operation::factory()->forSubject($owner, OperationType::Archive)->create()],
    'a submission' => [fn (Team $owner) => Submission::factory()->create(['form_id' => Form::factory()->ownedBy($owner)])],
    'a submission attachment' => [fn (Team $owner) => SubmissionAttachment::factory()->create(['submission_id' => Submission::factory()->state(['form_id' => Form::factory()->ownedBy($owner)])])],
    'a private data table' => [fn (Team $owner) => DataTable::factory()->ownedBy($owner)->create()],
    'a variable of a private data table' => [fn (Team $owner) => Variable::factory()->create(['data_table_id' => DataTable::factory()->ownedBy($owner)])],
    'an owner\'s variable in a shared data table' => [fn (Team $owner) => Variable::factory()->ownedBy($owner)->create()],
    'a record' => [fn (Team $owner) => Record::factory()->create(['submission_id' => Submission::factory()->state(['form_id' => Form::factory()->ownedBy($owner)])])],
    'a private entity list' => [fn (Team $owner) => EntityList::factory()->ownedBy($owner)->create()],
    'an entity of a private list' => [fn (Team $owner) => Entity::factory()->create(['entity_list_id' => EntityList::factory()->ownedBy($owner)])],
    'an owner\'s entity in a shared list' => [fn (Team $owner) => Entity::factory()->ownedBy($owner)->create()],
    'an entity adopted from a submission' => [fn (Team $owner) => Entity::factory()->fromSubmission(Submission::factory()->create(['form_id' => Form::factory()->ownedBy($owner)]))->create()],
]);

it('reports no owner for shared rows', function (Closure $sharedRow) {
    expect($sharedRow()->fresh()->ownerId())->toBeNull();
})->with([
    'a language' => [fn () => Language::factory()->create()],
    'a shared template' => [fn () => Template::factory()->shared()->create()],
    'the platform project' => [fn () => Project::factory()->platform()->create()],
    'an operation on a shared template' => [fn () => Operation::factory()->create()],
    'a shared data table' => [fn () => DataTable::factory()->shared()->create()],
    'a platform entity in a shared list' => [fn () => Entity::factory()->create()],
]);
