<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Stats4sd\OdkLink\Core\Actions\DeleteForm;
use Stats4sd\OdkLink\Core\Actions\DeleteTemplate;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\DeletionRefused;
use Stats4sd\OdkLink\Core\Models\AppUser;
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
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Models\Variable;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\Central\FakeCentralWorkbookChecker;
use Stats4sd\OdkLink\Core\Tests\Support\DeletionScenarios;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;
use Stats4sd\OdkLink\Core\Tests\Support\StoredFiles;

/*
 * U5, U7, P17, F36 / L82: no delete removes content somebody depends on. A guarded model refuses with a named
 * reason before anything is touched, so a stock delete is safe; the delete actions remove what belongs to
 * the row and leave no polymorphic orphan behind.
 */

beforeEach(function () {
    Storage::fake('local');
});

/** One case per blocker of the guarded-model table in section 5.9 of the C2 design: a blocked row and its code. */
dataset('blocked rows', [
    'a template with a form' => [function () {
        $template = Template::factory()->create();
        Form::factory()->create(['template_id' => $template->id]);

        return [$template, 'forms_exist'];
    }],
    'a template with an owner\'s module' => [function () {
        $template = Template::factory()->create();
        Module::factory()->ownedBy(Team::factory()->create())->create(['template_id' => $template->id]);

        return [$template, 'owner_content_exists'];
    }],
    'a template with an owner\'s replacement variant' => [function () {
        $module = Module::factory()->create();
        ModuleVariant::factory()->replacementFor(Team::factory()->create())->create(['module_id' => $module->id]);

        return [$module->template, 'owner_content_exists'];
    }],
    'a template with an owner\'s list' => [function () {
        $template = Template::factory()->create();
        ChoiceList::factory()->ownedBy(Team::factory()->create())->create(['template_id' => $template->id]);

        return [$template, 'owner_content_exists'];
    }],
    'a template with an owner\'s choice' => [function () {
        $list = ChoiceList::factory()->create();
        Choice::factory()->ownedBy(Team::factory()->create())->create(['choice_list_id' => $list->id]);

        return [$list->template, 'owner_content_exists'];
    }],
    'a template with a hidden choice' => [function () {
        $choice = Choice::factory()->create();
        HiddenChoice::factory()->create(['choice_id' => $choice->id]);

        return [$choice->choiceList->template, 'owner_content_exists'];
    }],
    'a template with an owner\'s text' => [function () {
        $row = SurveyRow::factory()->create();
        Text::factory()->forItem($row)->ownedBy(Team::factory()->create())->create();

        return [$row->variant->module->template, 'owner_content_exists'];
    }],
    'a template with an owner\'s mapping' => [function () {
        $template = Template::factory()->create();
        DataMapping::factory()->ownedBy(Team::factory()->create())->create(['template_id' => $template->id]);

        return [$template, 'owner_content_exists'];
    }],
    'a template with an active operation' => [function () {
        $template = Template::factory()->create();
        Operation::factory()->forSubject($template, OperationType::TemplateImport)->running()->create();

        return [$template, 'operation_active'];
    }],
    'a form with a submission' => [function () {
        $form = Form::factory()->create();
        Submission::factory()->create(['form_id' => $form->id]);

        return [$form, 'submissions_exist'];
    }],
    'a form with an active operation' => [function () {
        $form = Form::factory()->create();
        Operation::factory()->forSubject($form, OperationType::Pull)->queued()->create();

        return [$form, 'operation_active'];
    }],
    'the current revision of a template, with its workbook' => [function () {
        $revision = TemplateRevision::factory()->imported()->create();
        $revision->template->forceFill(['current_revision_id' => $revision->id])->save();
        StoredFiles::store($revision, TemplateRevision::WORKBOOK_COLLECTION);

        return [$revision, 'is_current'];
    }],
    'a revision a build was made from' => [function () {
        $build = FormBuild::factory()->create();

        return [$build->templateRevision, 'builds_exist'];
    }],
    'a module a form selects' => [function () {
        $formModule = FormModule::factory()->create();

        return [$formModule->module, 'forms_use_module'];
    }],
    'a module another owner has replaced' => [function () {
        $module = Module::factory()->create();
        ModuleVariant::factory()->replacementFor(Team::factory()->create())->create(['module_id' => $module->id]);

        return [$module, 'owner_content_exists'];
    }],
    'the template variant of a module' => [fn () => [ModuleVariant::factory()->create(), 'template_content']],
    'a list a survey row uses' => [function () {
        $list = ChoiceList::factory()->create();
        SurveyRow::factory()->select($list)->create();

        return [$list, 'in_use'];
    }],
    'a list an attachment is built from' => [function () {
        $list = ChoiceList::factory()->create();
        TemplateAttachment::factory()->fromChoiceList($list)->create(['template_id' => $list->template_id]);

        return [$list, 'in_use'];
    }],
    'a list an owner has added a choice to' => [function () {
        $list = ChoiceList::factory()->create();
        Choice::factory()->ownedBy(Team::factory()->create())->create(['choice_list_id' => $list->id]);

        return [$list, 'owner_content_exists'];
    }],
    'a template choice an owner hides' => [function () {
        $choice = Choice::factory()->create();
        HiddenChoice::factory()->create(['choice_id' => $choice->id]);

        return [$choice, 'owner_content_exists'];
    }],
    'a template choice an owner has reworded' => [function () {
        $choice = Choice::factory()->create();
        Text::factory()->forItem($choice)->ownedBy(Team::factory()->create())->create();

        return [$choice, 'owner_content_exists'];
    }],
    'a language a text is written in' => [fn () => [Text::factory()->create()->language, 'in_use']],
    'a language an owner collects in' => [fn () => [OwnerLanguage::factory()->create()->language, 'in_use']],
    'the default language of a template' => [function () {
        $language = Language::factory()->create();
        Template::factory()->create(['default_language_id' => $language->id]);

        return [$language, 'in_use'];
    }],
    'a data table with a record' => [fn () => [Record::factory()->create()->dataTable, 'records_exist']],
    'a data table a template maps to' => [fn () => [DataMapping::factory()->create()->dataTable, 'in_use']],
    'a variable whose table has records' => [function () {
        $record = Record::factory()->create();

        return [Variable::factory()->create(['data_table_id' => $record->data_table_id]), 'records_exist'];
    }],
    'an entity list an attachment names' => [function () {
        $list = EntityList::factory()->create(['name' => 'farms']);
        TemplateAttachment::factory()->fromEntityList('farms')->create();

        return [$list, 'in_use'];
    }],
    'an entity list holding entities from submissions' => [function () {
        $list = EntityList::factory()->create();
        Entity::factory()->fromSubmission()->create(['entity_list_id' => $list->id]);

        return [$list, 'adopted_entities_exist'];
    }],
    'a form build, with its workbook' => [function () {
        $build = FormBuild::factory()->create();
        StoredFiles::store($build, FormBuild::WORKBOOK_COLLECTION);

        return [$build, 'immutable_history'];
    }],
    'a project with an app user' => [fn () => [AppUser::factory()->create()->project, 'in_use']],
    'a project whose owner has a form' => [function () {
        $project = Project::factory()->create();
        Form::factory()->ownedBy($project->owner_id)->create();

        return [$project, 'in_use'];
    }],
    'an owner with a submission' => [function () {
        $team = Team::factory()->create();
        Submission::factory()->create(['form_id' => Form::factory()->ownedBy($team)->create()->id]);

        return [$team, 'submissions_exist'];
    }],
    'an owner with nothing but an operation in its history' => [function () {
        $team = Team::factory()->create();
        Operation::factory()->forSubject($team, OperationType::Archive)->failed()->create();

        return [$team, 'owner_content_exists'];
    }],
]);

it('refuses to delete a blocked row, names the reason and removes nothing', function (Closure $arrange) {
    [$row, $code] = $arrange();
    $before = DeletionScenarios::counts();

    expect(fn () => $row->delete())->toThrow(function (DeletionRefused $refusal) use ($code, $row) {
        expect($refusal->blockerCodes())->toContain($code)
            ->and($refusal->impact->subjectId)->toBe($row->getKey())
            ->and($refusal->getMessage())->toContain('cannot be deleted');
    });

    expect(DeletionScenarios::counts())->toBe($before)
        ->and($row->fresh())->not->toBeNull();
})->with('blocked rows');

it('deletes a row nothing depends on', function (Closure $arrange) {
    $row = $arrange();

    expect($row->delete())->toBeTrue()
        ->and($row->fresh())->toBeNull();
})->with([
    'a language' => [fn () => Language::factory()->create()],
    'a revision that is not current, with no build' => [fn () => TemplateRevision::factory()->create()],
    'an empty module' => [fn () => Module::factory()->create()],
    'an owner\'s replacement variant' => [fn () => ModuleVariant::factory()->replacementFor(Team::factory()->create())->create()],
    'an empty list' => [fn () => ChoiceList::factory()->create()],
    'a template choice nobody has touched' => [fn () => Choice::factory()->create()],
    'an owner\'s own choice' => [fn () => Choice::factory()->ownedBy(Team::factory()->create())->create()],
    'an empty data table' => [fn () => DataTable::factory()->create()],
    'a variable of a table with no records' => [fn () => Variable::factory()->create()],
    'an entity list of platform entities' => [fn () => EntityList::factory()->create()],
    'a project with no app user and no form' => [fn () => Project::factory()->create()],
    'an owner with no ODK Link row' => [fn () => Team::factory()->create()],
]);

it('removes the stored file with a revision that may be deleted', function () {
    $revision = TemplateRevision::factory()->create();
    StoredFiles::store($revision, TemplateRevision::WORKBOOK_COLLECTION);

    $revision->delete();

    expect(DB::table('media')->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('is stopped by a foreign key when a guarded row is deleted without its model', function () {
    $template = Template::factory()->create();
    Form::factory()->create(['template_id' => $template->id]);

    expect(fn () => DB::table('odk_templates')->where('id', $template->id)->delete())
        ->toThrow(fn (QueryException $exception) => expect($exception->errorInfo[1])->toBe(1451));
});

it('deletes a template with exactly its own content and leaves no orphan', function () {
    $other = DeletionScenarios::importedTemplate();
    $before = DeletionScenarios::counts();
    $template = DeletionScenarios::importedTemplate();
    $dataTableId = DataMapping::query()->where('template_id', $template->id)->value('data_table_id');

    $impact = app(DeleteTemplate::class)->handle(Actor::system('test'), $template);

    expect(collect($impact->toArray()['removes'])->pluck('count', 'kind')->all())->toBe([
        'template_revisions' => 2,
        'template_attachments' => 2,
        'modules' => 1,
        'module_variants' => 1,
        'survey_rows' => 2,
        'choice_lists' => 1,
        'choices' => 2,
        'texts' => 4,
        'data_mappings' => 1,
        'data_tables' => 1,
        'variables' => 1,
        'operations' => 1,
        'media' => 3,
    ]);

    // The table existed only for this template and held no record, so it went too. Each text brought its own language.
    expect(DeletionScenarios::counts())->toBe([
        ...$before,
        'odk_languages' => $before['odk_languages'] + 4,
    ])
        ->and(DeletionScenarios::orphans())->toBe(['texts' => 0, 'media' => 0, 'operations' => 0])
        ->and(Template::query()->pluck('id')->all())->toBe([$other->id])
        ->and(DataTable::query()->find($dataTableId))->toBeNull();
});

it('keeps a data table another template feeds or that holds records, and its variables', function (Closure $keep) {
    $template = DeletionScenarios::importedTemplate();
    $dataTableId = DataMapping::query()->where('template_id', $template->id)->value('data_table_id');
    $keep($dataTableId);

    $impact = app(DeleteTemplate::class)->handle(Actor::system('test'), $template);
    $removed = collect($impact->toArray()['removes'])->pluck('count', 'kind');

    expect($removed->has('data_tables'))->toBeFalse()
        ->and($removed->has('variables'))->toBeFalse()
        ->and(DataTable::query()->find($dataTableId))->not->toBeNull()
        ->and(Variable::query()->where('data_table_id', $dataTableId)->count())->toBe(1)
        ->and(Variable::query()->where('data_table_id', $dataTableId)->value('choice_list_id'))->toBeNull();
})->with([
    'another template maps to it' => [fn (int $dataTableId) => DataMapping::factory()->create(['data_table_id' => $dataTableId])],
    'it holds a record' => [fn (int $dataTableId) => Record::factory()->create(['data_table_id' => $dataTableId])],
]);

it('refuses to delete a template while an owner has a variable in one of its tables', function () {
    $template = DeletionScenarios::importedTemplate();
    $team = Team::factory()->create();
    Variable::factory()->ownedBy($team)->create(['data_table_id' => DataMapping::query()->where('template_id', $template->id)->value('data_table_id')]);

    expect(fn () => app(DeleteTemplate::class)->handle(Actor::system('test'), $template))
        ->toThrow(fn (DeletionRefused $refusal) => expect($refusal->blockerCodes())->toBe(['owner_content_exists']));
});

it('deletes a really imported template with everything its imports created', function () {
    Storage::fake('local');
    installImportLanguages();
    FakeCentralWorkbookChecker::install();
    $before = DeletionScenarios::counts();
    $template = importedTemplate();
    importWorkbook($template, workbookPath('template-v2.xlsx'));
    importWorkbook($template, workbookPath('malformed/duplicate-choices.xlsx'));

    app(DeleteTemplate::class)->handle(Actor::system('test'), $template);

    expect(DeletionScenarios::counts())->toBe($before)
        ->and(DeletionScenarios::orphans())->toBe(['texts' => 0, 'media' => 0, 'operations' => 0]);
});

it('refuses to delete a template through the action while a form exists, and removes nothing', function () {
    $template = DeletionScenarios::importedTemplate();
    Form::factory()->create(['template_id' => $template->id]);
    $before = DeletionScenarios::counts();

    expect(fn () => app(DeleteTemplate::class)->handle(Actor::system('test'), $template))
        ->toThrow(fn (DeletionRefused $refusal) => expect($refusal->blockerCodes())->toBe(['forms_exist']));

    expect(DeletionScenarios::counts())->toBe($before)
        ->and($template->fresh()->current_revision_id)->not->toBeNull();
});

it('keeps the rows and the files when the transaction around a delete rolls back', function () {
    $template = DeletionScenarios::importedTemplate();
    $before = DeletionScenarios::counts();

    try {
        DB::transaction(function () use ($template) {
            app(DeleteTemplate::class)->handle(Actor::system('test'), $template);

            throw new RuntimeException('The caller changed its mind.');
        });
    } catch (RuntimeException) {
        // The caller's own failure.
    }

    expect(DeletionScenarios::counts())->toBe($before);
});

it('deletes a form with its builds, operations, files and its owner\'s content under the template, and nothing else', function () {
    $template = DeletionScenarios::importedTemplate();
    $otherForm = DeletionScenarios::teamFormOn($template, Team::factory()->create());
    $team = Team::factory()->create();
    $before = DeletionScenarios::counts();
    $form = DeletionScenarios::teamFormOn($template, $team);

    $impact = app(DeleteForm::class)->handle(Actor::system('test'), $form);

    expect(collect($impact->toArray()['removes'])->pluck('count', 'kind')->all())->toBe([
        'form_modules' => 2,
        'app_user_forms' => 1,
        'form_builds' => 1,
        'modules' => 1,
        'module_variants' => 2,
        'survey_rows' => 2,
        'choice_lists' => 1,
        'choices' => 2,
        'hidden_choices' => 1,
        'texts' => 5,
        'data_mappings' => 1,
        'operations' => 1,
        'media' => 3,
    ]);

    // What stays is what is not the form's: the app user and its project, the mapped data table, the languages.
    expect(DeletionScenarios::counts())->toBe([
        ...$before,
        'odk_languages' => $before['odk_languages'] + 5,
        'odk_projects' => $before['odk_projects'] + 1,
        'odk_app_users' => $before['odk_app_users'] + 1,
        'odk_data_tables' => $before['odk_data_tables'] + 1,
    ])
        ->and(DeletionScenarios::orphans())->toBe(['texts' => 0, 'media' => 0, 'operations' => 0])
        ->and(Form::query()->pluck('id')->all())->toBe([$otherForm->id])
        ->and(DB::table('odk_modules')->where('owner_id', $team->id)->count())->toBe(0)
        ->and(DB::table('odk_texts')->where('owner_id', $team->id)->count())->toBe(0);
});

it('lets the template go once every form on it has been deleted', function () {
    $template = DeletionScenarios::importedTemplate();
    $first = DeletionScenarios::teamFormOn($template, Team::factory()->create());
    $second = DeletionScenarios::teamFormOn($template, Team::factory()->create());

    expect($template->deletionImpact()->hasBlocker('owner_content_exists'))->toBeTrue();

    app(DeleteForm::class)->handle(Actor::system('test'), $first);
    app(DeleteForm::class)->handle(Actor::system('test'), $second);

    expect($template->deletionImpact()->canDelete())->toBeTrue();

    app(DeleteTemplate::class)->handle(Actor::system('test'), $template);

    expect(Template::query()->count())->toBe(0)
        ->and(DeletionScenarios::orphans())->toBe(['texts' => 0, 'media' => 0, 'operations' => 0])
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('refuses to delete a form through the action while it has a submission, and removes nothing', function () {
    $template = DeletionScenarios::importedTemplate();
    $form = DeletionScenarios::teamFormOn($template, Team::factory()->create());
    Submission::factory()->create(['form_id' => $form->id]);
    $before = DeletionScenarios::counts();

    expect(fn () => app(DeleteForm::class)->handle(Actor::system('test'), $form))
        ->toThrow(fn (DeletionRefused $refusal) => expect($refusal->blockerCodes())->toBe(['submissions_exist']));

    expect(DeletionScenarios::counts())->toBe($before)
        ->and($form->fresh()->draft_build_id)->not->toBeNull();
});

it('refuses deletion even when the user can manage templates and manage and deploy forms', function () {
    $user = User::create(['name' => 'Editor']);
    $template = Template::factory()->create();
    $form = Form::factory()->create();

    GrantTable::install()
        ->grant($user, Ability::TemplatesManage, Access::Change)
        ->grant($user, [Ability::FormsManage, Ability::FormsDeploy], Access::Change, $form->owner);

    expect(fn () => app(DeleteTemplate::class)->handle(Actor::user($user), $template))->toThrow(AccessDenied::class)
        ->and(fn () => app(DeleteForm::class)->handle(Actor::user($user), $form))->toThrow(AccessDenied::class);
});

it('guards the delete actions', function (Closure $subject, string $action, Ability $ability) {
    $subject = $subject();

    expectGuarded(fn (Actor $actor) => app($action)->handle($actor, $subject), $ability, $subject);

    expect($subject->fresh())->toBeNull();
})->with([
    'DeleteTemplate on a shared template' => [fn () => DeletionScenarios::importedTemplate(), DeleteTemplate::class, Ability::TemplatesDelete],
    'DeleteTemplate on a private template' => [fn () => Template::factory()->ownedBy(Team::factory()->create())->create(), DeleteTemplate::class, Ability::TemplatesDelete],
    'DeleteForm' => [fn () => DeletionScenarios::teamFormOn(DeletionScenarios::importedTemplate(), Team::factory()->create()), DeleteForm::class, Ability::FormsDelete],
]);
