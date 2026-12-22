<?php

/*
 * C4 design section 8: `FormValidator` reports every local problem of a resolved form at once. One test per
 * `ProblemCode` (L66 duplicate names, L81 missing labels, L71 stale text, D5 a changed base, D7 collisions),
 * and the code, its level and its sentence are held together.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Enums\AttachmentSource;
use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Exceptions\DeployRefused;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Forms\DefinitionProblem;
use Stats4sd\OdkLink\Core\Forms\ProblemCode;
use Stats4sd\OdkLink\Core\Imports\Template\OwnerCollision;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormModule;
use Stats4sd\OdkLink\Core\Models\HiddenChoice;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\OwnerLanguage;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateAttachment;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\StoredFiles;

beforeEach(fn () => prepareImports());

/** `template-v1` with its three attachment files stored: a template whose forms have nothing to report. */
function buildableTemplate(): Template
{
    $template = importedTemplate();

    foreach (TemplateAttachment::query()->where('template_id', $template->id)->get() as $attachment) {
        StoredFiles::store($attachment, TemplateAttachment::FILE_COLLECTION, $attachment->name, 'synthetic');
    }

    return $template;
}

/**
 * The parameters of each problem of that code the form has.
 *
 * @return list<array<string, mixed>>
 */
function problemsOf(Form $form, ProblemCode $code): array
{
    return array_map(fn (DefinitionProblem $problem): array => $problem->params, validateForm($form)->of($code));
}

/** Leaves a module out of the form, whatever its settings. */
function withoutFormModule(Form $form, string $key): Form
{
    DB::table('odk_form_modules')
        ->where('form_id', $form->id)
        ->whereIn('module_id', DB::table('odk_modules')->where('template_id', $form->template_id)->where('key', $key)->select('id'))
        ->update(['included' => false]);

    return $form;
}

/** A module of the form owner's own, selected last in the form, with questions of these names. */
function validatedOwnModule(Form $form, string $key, string ...$questions): Module
{
    $module = Module::factory()->ownedBy($form->owner_id)->create(['template_id' => $form->template_id, 'key' => $key, 'label' => $key]);
    $variant = ModuleVariant::factory()->create(['module_id' => $module->id]);

    foreach ($questions as $name) {
        SurveyRow::factory()->create(['module_variant_id' => $variant->id, 'name' => $name, 'type' => 'calculate']);
    }

    FormModule::factory()->create(['form_id' => $form->id, 'module_id' => $module->id, 'position' => 99]);

    return $module;
}

/** Removes the template's label of a question or choice in those languages. */
function removeTemplateLabel(SurveyRow | Choice $item, string ...$tags): void
{
    DB::table('odk_texts')
        ->where('item_type', MorphAliases::aliasFor($item::class))
        ->where('item_id', $item->id)
        ->where('field', TextField::Label->value)
        ->whereNull('owner_id')
        ->whereIn('language_id', array_map(languageId(...), $tags))
        ->delete();
}

it('finds nothing in a complete form', function () {
    $validation = validateForm(formOf(buildableTemplate()));

    // `hh_label` is a `calculate` with no label, and `hh_size` has no `fr-SN` hint: neither is a problem.
    expect($validation->problems)->toBe([])
        ->and($validation->passes())->toBeTrue()
        ->and($validation->definition->row('hh_label')->texts)->toBe([]);
});

describe('blocking problems', function () {
    it('reports a form with no question', function () {
        $template = buildableTemplate();
        $form = formOf($template);
        $other = formOf($template);
        DB::table('odk_form_modules')->where('form_id', $form->id)->update(['included' => false]);

        expect(problemsOf($form, ProblemCode::FormEmpty))->toBe([[]])
            ->and(problemsOf($other, ProblemCode::FormEmpty))->toBe([]);
    });

    it('reports a form whose only rows are structure as empty', function () {
        $template = buildableTemplate();
        $form = formOf($template);
        DB::table('odk_form_modules')->where('form_id', $form->id)->update(['included' => false]);
        $module = validatedOwnModule($form, 'team_extra');
        $variant = ModuleVariant::query()->where('module_id', $module->id)->sole();
        SurveyRow::factory()->group()->create(['module_variant_id' => $variant->id, 'name' => 'team_group']);
        SurveyRow::factory()->closing('team_group')->create(['module_variant_id' => $variant->id]);

        expect(problemsOf($form, ProblemCode::FormEmpty))->toBe([[]]);
    });

    it('reports a name two questions of the form have, with their modules (L66)', function () {
        $template = buildableTemplate();
        $form = formOf($template);
        $other = formOf($template);
        validatedOwnModule($form, 'team_extra', 'hh_size', 'team_question');

        expect(problemsOf($form, ProblemCode::DuplicateQuestionName))->toBe([['name' => 'hh_size', 'modules' => ['household', 'team_extra']]])
            ->and(validateForm($form)->passes())->toBeFalse()
            ->and(validateForm($other)->problems)->toBe([]);
    });

    it('reports an owner\'s choice that has the name and filter of a template choice (D7)', function () {
        $template = buildableTemplate();
        $team = Team::factory()->create();
        $form = formOf($template, $team);
        $other = formOf($template);
        $district = baseList($template, 'district');
        Choice::factory()->ownedBy($team)->filtered('north')->create(['choice_list_id' => $district->id, 'name' => 'central']);
        // The same name under a filter the template does not use it with is another choice.
        Choice::factory()->ownedBy($team)->filtered('east')->create(['choice_list_id' => $district->id, 'name' => 'central']);

        expect(problemsOf($form, ProblemCode::OwnerCollision))->toBe([['kind' => OwnerCollision::CHOICE, 'name' => 'central', 'in' => 'district']])
            ->and(problemsOf($other, ProblemCode::OwnerCollision))->toBe([]);
    });

    it('reports a question and a choice once each with every language their label is missing in (L81)', function () {
        $template = buildableTemplate();
        $form = formOf($template);
        removeTemplateLabel(baseRow($template, 'region'), 'fr');
        removeTemplateLabel(baseChoice($template, 'crop_list', 'maize'), 'fr', 'fr-SN');

        expect(problemsOf($form, ProblemCode::LabelMissing))->toBe([
            ['item' => 'region', 'module' => 'household', 'languages' => ['fr']],
            ['item' => 'crop_list/maize', 'list' => 'crop_list', 'languages' => ['fr', 'fr-SN']],
        ]);
    });

    it('reports a label an owner blanked, and only for that owner', function () {
        $template = buildableTemplate();
        $form = formOf($template);
        $other = formOf($template);
        setOwnerText($form, baseRow($template, 'region'), 'en', '  ');

        expect(problemsOf($form, ProblemCode::LabelMissing))->toBe([['item' => 'region', 'module' => 'household', 'languages' => ['en']]])
            ->and(problemsOf($other, ProblemCode::LabelMissing))->toBe([]);
    });

    it('lets through a question with no label in any language where it has a hint', function () {
        $template = buildableTemplate();
        $form = formOf($template);
        // `respondent_name` has a hint in all three languages; `hh_size` has none in `fr-SN`.
        removeTemplateLabel(baseRow($template, 'respondent_name'), 'en', 'fr', 'fr-SN');
        removeTemplateLabel(baseRow($template, 'hh_size'), 'en', 'fr', 'fr-SN');

        expect(problemsOf($form, ProblemCode::LabelMissing))->toBe([['item' => 'hh_size', 'module' => 'household', 'languages' => ['fr-SN']]]);
    });

    it('reports a select whose list the form cannot have', function () {
        $template = buildableTemplate();
        $form = formOf($template);
        $theirList = ChoiceList::factory()->ownedBy(Team::factory()->create())->create(['template_id' => $template->id, 'list_name' => 'their_crops']);
        Choice::factory()->create(['choice_list_id' => $theirList->id]);
        DB::table('odk_survey_rows')->where('id', baseRow($template, 'crop')->id)->update(['type' => 'select_one their_crops', 'choice_list_id' => $theirList->id]);
        DB::table('odk_survey_rows')->where('id', baseRow($template, 'income')->id)->update(['choice_list_id' => null]);

        expect(problemsOf($form, ProblemCode::ChoiceListMissing))->toBe([
            ['question' => 'crop', 'list' => 'their_crops'],
            ['question' => 'income', 'list' => 'income_src'],
        ]);
    });

    it('reports a list once when the owner hides every choice of it', function () {
        $template = buildableTemplate();
        $team = Team::factory()->create();
        $form = formOf($template, $team);
        $other = formOf($template);
        $closing = ModuleVariant::query()->where('module_id', baseModule($template, 'closing')->id)->sole();
        SurveyRow::factory()->select(baseList($template, 'crop_use'))->create(['module_variant_id' => $closing->id, 'name' => 'main_use', 'type' => 'select_one crop_use']);

        foreach (['food', 'sale'] as $name) {
            HiddenChoice::factory()->create(['owner_id' => $team->id, 'choice_id' => baseChoice($template, 'crop_use', $name)->id]);
        }

        expect(problemsOf($form, ProblemCode::ChoiceListEmpty))->toBe([]);

        HiddenChoice::factory()->create(['owner_id' => $team->id, 'choice_id' => baseChoice($template, 'crop_use', 'feed')->id]);

        expect(problemsOf($form, ProblemCode::ChoiceListEmpty))->toBe([['list' => 'crop_use']])
            ->and(problemsOf($other, ProblemCode::ChoiceListEmpty))->toBe([]);
    });

    it('reports an expression that refers to a question of a module left out', function () {
        $template = buildableTemplate();
        DB::table('odk_survey_rows')->where('id', baseRow($template, 'income')->id)->update(['relevant' => '${area} > 0 and ${hh_size} > ${ area }']);
        $form = formOf($template);
        $other = withoutFormModule(formOf($template), 'crops');

        expect(problemsOf($form, ProblemCode::UnknownReference))->toBe([])
            ->and(problemsOf($other, ProblemCode::UnknownReference))->toBe([['question' => 'income', 'module' => 'livelihoods', 'names' => ['area']]]);
    });

    it('reports a text that refers to a question the form does not have', function () {
        $template = buildableTemplate();
        $form = formOf($template);
        $other = formOf($template);
        setOwnerText($form, baseRow($template, 'end_note'), 'fr', 'Merci ${respondent_name}, ${nobody}');

        expect(problemsOf($form, ProblemCode::UnknownReference))->toBe([['question' => 'end_note', 'module' => 'closing', 'names' => ['nobody']]])
            ->and(problemsOf($other, ProblemCode::UnknownReference))->toBe([]);
    });

    it('reports a file with no stored file and a file nothing defines, and not an entity list', function () {
        $template = importedTemplate();
        DB::table('odk_template_attachments')->where('template_id', $template->id)->where('name', 'farms.csv')
            ->update(['source' => AttachmentSource::EntityList->value, 'entity_list_name' => 'farms']);
        DB::table('odk_survey_rows')->where('id', baseRow($template, 'village')->id)->update(['attachment_name' => 'undefined.csv']);
        $form = formOf($template);

        expect(problemsOf($form, ProblemCode::AttachmentMissing))->toBe([
            ['name' => 'undefined.csv', 'questions' => ['village']],
            ['name' => 'logo.png', 'questions' => ['livelihoods_note']],
        ]);

        StoredFiles::store(TemplateAttachment::query()->where('template_id', $template->id)->where('name', 'logo.png')->sole(), TemplateAttachment::FILE_COLLECTION, 'logo.png');

        expect(problemsOf($form, ProblemCode::AttachmentMissing))->toBe([['name' => 'undefined.csv', 'questions' => ['village']]]);
    });

    it('reports the root and a template repeat that no data table is set for', function () {
        $template = buildableTemplate();
        $form = formOf($template);
        DB::table('odk_data_mappings')->where('template_id', $template->id)->whereIn('path', ['', '/crop_rep/plot_rep'])->delete();

        expect(problemsOf($form, ProblemCode::MappingMissing))->toBe([['path' => ''], ['path' => '/crop_rep/plot_rep']]);
    });

    it('does not report an owner\'s own repeat that has no table yet', function () {
        $form = formOf(buildableTemplate());
        $module = validatedOwnModule($form, 'team_extra');
        $variant = ModuleVariant::query()->where('module_id', $module->id)->sole();
        SurveyRow::factory()->repeat()->create(['module_variant_id' => $variant->id, 'name' => 'team_rep']);
        SurveyRow::factory()->create(['module_variant_id' => $variant->id, 'name' => 'team_item', 'type' => 'calculate', 'path' => '/team_rep']);
        SurveyRow::factory()->create(['module_variant_id' => $variant->id, 'name' => '__end:team_rep', 'type' => 'end repeat']);

        $validation = validateForm($form);

        expect($validation->definition->mappings['/team_rep']->dataTableId)->toBeNull()
            ->and($validation->blocking())->toBe([]);
    });

    it('reports a data table that is private to another owner', function () {
        $template = buildableTemplate();
        $team = Team::factory()->create();
        $form = formOf($template, $team);
        $table = DB::table('odk_data_mappings')->where('template_id', $template->id)->where('path', '/asset_rep')->value('data_table_id');

        DB::table('odk_data_tables')->where('id', $table)->update(['owner_id' => $team->id]);

        expect(problemsOf($form, ProblemCode::MappingTableNotPermitted))->toBe([]);

        DB::table('odk_data_tables')->where('id', $table)->update(['owner_id' => Team::factory()->create()->id]);

        expect(problemsOf($form, ProblemCode::MappingTableNotPermitted))->toBe([['path' => '/asset_rep']]);
    });

    it('reports a question whose variable exists with another type', function () {
        $template = buildableTemplate();
        $form = formOf($template);
        DB::table('odk_variables')->where('name', 'hh_size')->update(['type' => 'text']);

        expect(problemsOf($form, ProblemCode::VariableTypeConflict))
            ->toBe([['name' => 'hh_size', 'table' => 'synthetic_household_survey', 'existing' => 'text', 'incoming' => 'integer']]);
    });
});

describe('warnings', function () {
    it('warns that the template\'s content changed under a replacement (D5)', function () {
        $template = buildableTemplate();
        $team = Team::factory()->create();
        $form = formOf($template, $team);
        $other = formOf($template);
        $closing = baseModule($template, 'closing');
        DB::table('odk_modules')->where('id', $closing->id)->update(['is_replaceable' => true]);
        $templateHash = ModuleVariant::query()->where('module_id', $closing->id)->sole()->content_hash;
        $replacement = ModuleVariant::factory()->replacementFor($team)->create(['module_id' => $closing->id, 'base_content_hash' => $templateHash]);
        SurveyRow::factory()->create(['module_variant_id' => $replacement->id, 'name' => 'team_total', 'type' => 'calculate']);

        expect(validateForm($form)->problems)->toBe([]);

        DB::table('odk_module_variants')->where('module_id', $closing->id)->whereNull('owner_id')->update(['content_hash' => hash('sha256', 'changed')]);

        $validation = validateForm($form);

        expect(problemsOf($form, ProblemCode::ReplacementBaseChanged))->toBe([['module' => 'closing']])
            ->and($validation->passes())->toBeTrue()
            ->and(validateForm($other)->problems)->toBe([]);
    });

    it('warns once per module and per list with the number of texts written for a source that changed (L71)', function () {
        $template = buildableTemplate();
        $form = formOf($template);
        $other = formOf($template);
        $items = [baseRow($template, 'region'), baseChoice($template, 'crop_list', 'maize'), baseChoice($template, 'crop_list', 'beans')];

        foreach ($items as $item) {
            setOwnerText($form, $item, 'fr', 'Texte de l\'équipe');
        }

        setOwnerText($form, baseRow($template, 'district'), 'fr', 'Texte de l\'équipe');

        expect(validateForm($form)->problems)->toBe([]);

        foreach ($items as $item) {
            DB::table('odk_texts')
                ->where('item_type', MorphAliases::aliasFor($item::class))->where('item_id', $item->id)
                ->where('field', TextField::Label->value)->where('language_id', languageId('fr'))->whereNull('owner_id')
                ->update(['text' => 'Nouveau texte du modèle']);
        }

        expect(problemsOf($form, ProblemCode::TextStale))->toBe([
            ['in' => 'module', 'name' => 'household', 'count' => 1],
            ['in' => 'list', 'name' => 'crop_list', 'count' => 2],
        ])
            ->and(validateForm($form)->passes())->toBeTrue()
            ->and(validateForm($other)->problems)->toBe([]);
    });

    it('warns that the template\'s default language is not one of the form\'s', function () {
        $template = buildableTemplate();
        $team = Team::factory()->create();
        $form = formOf($template, $team);
        OwnerLanguage::factory()->create(['owner_id' => $team->id, 'language_id' => languageId('fr'), 'position' => 1]);

        expect(validateForm($form)->problems)->toEqual([ProblemCode::DefaultLanguageUnavailable->problem(['used' => 'fr'])])
            ->and(validateForm($form)->passes())->toBeTrue();
    });

    it('warns that the instance name was dropped', function () {
        $template = buildableTemplate();
        // Nothing else in the form may refer to the module left out.
        DB::table('odk_survey_rows')->where('id', baseRow($template, 'hh_label')->id)->update(['calculation' => '1']);
        $form = withoutFormModule(formOf($template), 'household');

        expect(validateForm($form)->problems)->toEqual([ProblemCode::InstanceNameDropped->problem()])
            ->and(validateForm($form)->passes())->toBeTrue();
    });

    it('warns of an included module with no content', function () {
        $template = buildableTemplate();
        $form = formOf($template);
        validatedOwnModule($form, 'team_extra');
        DB::table('odk_survey_rows')
            ->where('module_variant_id', ModuleVariant::query()->where('module_id', baseModule($template, 'livelihoods')->id)->sole()->id)
            ->update(['retired_at' => now()]);

        expect(validateForm($form)->problems)->toEqual([
            ProblemCode::ModuleEmpty->problem(['module' => 'livelihoods']),
            ProblemCode::ModuleEmpty->problem(['module' => 'team_extra']),
        ])
            ->and(validateForm($form)->passes())->toBeTrue();
    });

    it('warns of a list that left the template and is kept for a question that still uses it', function () {
        $template = buildableTemplate();
        $form = formOf($template);
        $list = baseList($template, 'crop_use');
        DB::table('odk_choice_lists')->where('id', $list->id)->update(['retired_at' => now()]);
        DB::table('odk_choices')->where('choice_list_id', $list->id)->update(['retired_at' => now()]);

        expect(validateForm($form)->problems)->toEqual([ProblemCode::UsesRetiredList->problem(['list' => 'crop_use'])])
            ->and(validateForm($form)->passes())->toBeTrue();
    });
});

describe('the result', function () {
    it('separates what blocks a build from what is only a warning', function () {
        $template = buildableTemplate();
        $team = Team::factory()->create();
        $form = formOf($template, $team);
        OwnerLanguage::factory()->create(['owner_id' => $team->id, 'language_id' => languageId('fr'), 'position' => 1]);
        removeTemplateLabel(baseRow($template, 'region'), 'fr');
        removeTemplateLabel(baseRow($template, 'district'), 'fr');

        $validation = validateForm($form);
        $codes = fn (array $problems): array => array_map(fn (DefinitionProblem $problem): string => $problem->code->value, $problems);

        expect($codes($validation->problems))->toBe(['label_missing', 'label_missing', 'default_language_unavailable'])
            ->and($codes($validation->blocking()))->toBe(['label_missing', 'label_missing'])
            ->and($codes($validation->warnings()))->toBe(['default_language_unavailable'])
            ->and($validation->passes())->toBeFalse()
            ->and($validation->codes())->toBe(['label_missing', 'default_language_unavailable'])
            ->and($validation->of(ProblemCode::LabelMissing))->toHaveCount(2)
            ->and($validation->of(ProblemCode::FormEmpty))->toBe([])
            ->and($validation->definition->formId)->toBe($form->id)
            ->and($validation->problems[2]->toArray())->toBe(['code' => 'default_language_unavailable', 'blocking' => false, 'params' => ['used' => 'fr']]);
    });

    it('blocks a build on every code but the six warnings', function () {
        $warnings = array_values(array_filter(ProblemCode::cases(), fn (ProblemCode $code): bool => ! $code->isBlocking()));

        expect($warnings)->toBe([
            ProblemCode::ReplacementBaseChanged, ProblemCode::TextStale, ProblemCode::DefaultLanguageUnavailable,
            ProblemCode::InstanceNameDropped, ProblemCode::ModuleEmpty, ProblemCode::UsesRetiredList,
        ])
            ->and(ProblemCode::LabelMissing->problem()->isBlocking())->toBeTrue()
            ->and(ProblemCode::TextStale->problem()->isBlocking())->toBeFalse();
    });
});

describe('sentences', function () {
    it('has one sentence per problem code and no sentence without a code', function () {
        $sentences = trans('odk-link::forms.problems');

        expect(array_keys($sentences))->toEqualCanonicalizing(array_map(fn (ProblemCode $code): string => $code->value, ProblemCode::cases()))
            ->and(array_filter($sentences, fn (mixed $sentence): bool => ! is_string($sentence) || trim($sentence) === ''))->toBe([]);
    });

    it('has one sentence per refusal reason and no sentence without a reason', function () {
        $reasons = array_filter((new ReflectionClass(OwnerContentRefused::class))->getConstants(), is_string(...));
        $sentences = trans('odk-link::forms.refusals');

        expect($reasons)->not->toBe([])
            // The two refusals of a deploy share the file: `Unit/Central/DeployTranslationsTest` holds them.
            ->and(array_keys($sentences))->toEqualCanonicalizing([...array_values($reasons), ...DeployRefused::Reasons])
            ->and(array_filter($sentences, fn (mixed $sentence): bool => ! is_string($sentence) || trim($sentence) === ''))->toBe([]);

        foreach ($reasons as $reason) {
            expect(OwnerContentRefused::because($reason)->getMessage())->toBe($sentences[$reason])
                ->and(OwnerContentRefused::because($reason)->reason())->toBe($reason);
        }
    });

    it('writes a list parameter as a comma-separated list', function () {
        expect(ProblemCode::LabelMissing->problem(['item' => 'region', 'languages' => ['fr', 'fr-SN']])->message())->toBe('"region" has no label in: fr, fr-SN.')
            ->and(ProblemCode::DuplicateQuestionName->problem(['name' => 'age', 'modules' => ['household', 'team_extra']])->message())
            ->toBe('The name "age" is used by more than one question (modules: household, team_extra). A name must be unique in the whole form.')
            ->and(ProblemCode::FormEmpty->problem()->message())->toBe('The form has no question.');
    });

    it('leaves no placeholder in the sentence of a problem a form really has', function () {
        $template = importedTemplate();
        $team = Team::factory()->create();
        $form = formOf($template, $team);
        validatedOwnModule($form, 'team_extra', 'hh_size');
        Choice::factory()->ownedBy($team)->create(['choice_list_id' => baseList($template, 'crop_list')->id, 'name' => 'maize']);
        DB::table('odk_variables')->where('name', 'hh_size')->update(['type' => 'text']);
        DB::table('odk_data_mappings')->where('template_id', $template->id)->where('path', '/asset_rep')->delete();
        DB::table('odk_survey_rows')->where('id', baseRow($template, 'income')->id)->update(['choice_list_id' => null, 'relevant' => '${nobody} = 1']);

        $validation = validateForm($form);

        expect(count($validation->codes()))->toBeGreaterThanOrEqual(7);

        foreach ($validation->problems as $problem) {
            expect($problem->message())->not->toMatch('/:[a-z_]+/', $problem->code->value);
        }
    });

    it('says one stale text in the singular and several in the plural', function () {
        expect(ProblemCode::TextStale->problem(['in' => 'module', 'name' => 'household', 'count' => 1])->message())
            ->toBe('One text in the module "household" was written for a source text that has since changed.')
            ->and(ProblemCode::TextStale->problem(['in' => 'list', 'name' => 'crop_list', 'count' => 3])->message())
            ->toBe('3 texts in the list "crop_list" were written for a source text that has since changed.');
    });
});
