<?php

/*
 * C4 design sections 6 and 8: `FormResolver` is the single read of one owner's form.
 *
 * - L21, F5: an owner's replacement stands for a module only while the module is replaceable.
 * - L06, L07, F19: one list everywhere, template choices in template order without the owner's hides, then the owner's.
 * - L40: the owner's text in a language, else the template's in that language, never another language.
 * - L86: the owner's languages in its order, else the template's, default first.
 * - L69, F13: no other owner's content reaches the result. Every arrangement has a second team.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Actions\ResolveFormDefinition;
use Stats4sd\OdkLink\Core\Actions\ValidateFormDefinition;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\AttachmentSource;
use Stats4sd\OdkLink\Core\Enums\ManagedBy;
use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Forms\Definition\FormDefinition;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedChoice;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedMapping;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedModule;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedRow;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedText;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedVariable;
use Stats4sd\OdkLink\Core\Forms\FormResolver;
use Stats4sd\OdkLink\Core\Forms\FormValidation;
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
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\StoredFiles;

beforeEach(fn () => prepareImports());

/** Leaves modules out of a form whatever their settings, as a stored selection has it. */
function formWithoutModules(Form $form, string ...$keys): Form
{
    DB::table('odk_form_modules')
        ->where('form_id', $form->id)
        ->whereIn('module_id', DB::table('odk_modules')->where('template_id', $form->template_id)->whereIn('key', $keys)->select('id'))
        ->update(['included' => false]);

    return $form;
}

/**
 * A module of the team's own under the form's template, with a selection for it.
 *
 * @param  ?Form  $form  The form that selects it at `$position`, the later selections moving down. Null for no selection.
 * @param  list<array<string, mixed>>  $rows  Attributes of its survey rows, in order.
 */
function formOwnModule(Template $template, Team $team, string $key, array $rows, ?Form $form = null, int $position = 1): Module
{
    $module = Module::factory()->ownedBy($team)->create(['template_id' => $template->id, 'key' => $key, 'label' => $key]);
    $variant = ModuleVariant::factory()->create(['module_id' => $module->id]);

    foreach ($rows as $attributes) {
        SurveyRow::factory()->create(['module_variant_id' => $variant->id, ...$attributes]);
    }

    if ($form !== null) {
        DB::table('odk_form_modules')->where('form_id', $form->id)->where('position', '>=', $position)->increment('position');
        FormModule::factory()->create(['form_id' => $form->id, 'module_id' => $module->id, 'position' => $position]);
    }

    return $module;
}

/**
 * The team's replacement of a template module, with questions of these names.
 *
 * @param  array<string, mixed>  $attributes  For the variant.
 */
function formReplacement(Template $template, Team $team, string $key, array $questions, array $attributes = []): ModuleVariant
{
    $replacement = ModuleVariant::factory()->replacementFor($team)->create(['module_id' => baseModule($template, $key)->id, ...$attributes]);

    foreach ($questions as $name) {
        SurveyRow::factory()->create(['module_variant_id' => $replacement->id, 'name' => $name]);
    }

    return $replacement;
}

/** @return list<string> The question names of one module of the resolved form, in order. */
function resolvedNames(Form $form, string $moduleKey): array
{
    return array_map(fn (ResolvedRow $row): string => $row->name, resolveForm($form)->rowsOf($moduleKey));
}

/** The number of queries one resolution of the form runs. */
function resolveQueryCount(Form $form): int
{
    $form->refresh();
    DB::flushQueryLog();
    DB::enableQueryLog();

    app(FormResolver::class)->resolve($form);

    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

describe('modules', function () {
    it('resolves the included modules in the form\'s order, without a module left out or retired', function () {
        $template = importedTemplate();
        $form = formOf($template);
        $other = formOf($template);

        expect(resolvedModules($form))->toBe(['household', 'crops', 'livelihoods', 'closing']);

        formWithoutModules($form, 'livelihoods');
        DB::table('odk_modules')->where('id', baseModule($template, 'closing')->id)->update(['retired_at' => now()]);
        DB::table('odk_form_modules')->where('form_id', $form->id)->where('module_id', baseModule($template, 'crops')->id)->update(['position' => 0]);

        expect(resolvedModules($form))->toBe(['crops', 'household'])
            ->and(resolvedModules($other))->toBe(['household', 'crops', 'livelihoods']);
    });

    it('uses the template\'s content for a module nobody replaced', function () {
        $template = importedTemplate();
        $crops = resolveForm(formOf($template))->module('crops');
        $variant = ModuleVariant::query()->where('module_id', baseModule($template, 'crops')->id)->sole();

        expect($crops->source)->toBe(ResolvedModule::TEMPLATE)
            ->and($crops->variantId)->toBe($variant->id)
            ->and($crops->contentHash)->toBe($variant->content_hash)
            ->and($crops->managedBy)->toBeNull()
            ->and($crops->baseChanged)->toBeFalse();
    });

    it('uses an owner\'s replacement only while the module is replaceable, and only for that owner (L21)', function () {
        $template = importedTemplate();
        $team = Team::factory()->create();
        $form = formOf($template, $team);
        $other = formOf($template);
        $templateNames = resolvedNames($form, 'crops');
        $replacement = formReplacement($template, $team, 'crops', ['team_crop', 'team_area']);

        // A replacement row exists, and the module is fixed: the template's content stands (F5).
        expect(resolvedModules($form))->toBe(['household', 'crops', 'livelihoods', 'closing'])
            ->and(resolvedNames($form, 'crops'))->toBe($templateNames);

        DB::table('odk_modules')->where('id', baseModule($template, 'crops')->id)->update(['is_replaceable' => true]);

        $crops = resolveForm($form)->module('crops');

        expect(resolvedModules($form))->toBe(['household', 'crops (replacement)', 'livelihoods', 'closing'])
            ->and(resolvedNames($form, 'crops'))->toBe(['team_crop', 'team_area'])
            ->and($crops->variantId)->toBe($replacement->id)
            ->and($crops->managedBy)->toBe(ManagedBy::Team)
            ->and(resolvedModules($other))->toBe(['household', 'crops', 'livelihoods', 'closing'])
            ->and(resolvedNames($other, 'crops'))->toBe($templateNames);

        DB::table('odk_modules')->where('id', baseModule($template, 'crops')->id)->update(['is_replaceable' => false]);

        expect(resolvedNames($form, 'crops'))->toBe($templateNames);
    });

    it('says the base changed exactly when the replacement was made from other template content', function (bool $sameBase) {
        $template = importedTemplate();
        $team = Team::factory()->create();
        $form = formOf($template, $team);
        $crops = baseModule($template, 'crops');
        DB::table('odk_modules')->where('id', $crops->id)->update(['is_replaceable' => true]);
        $templateHash = ModuleVariant::query()->where('module_id', $crops->id)->sole()->content_hash;

        formReplacement($template, $team, 'crops', ['team_crop'], $sameBase ? ['base_content_hash' => $templateHash] : []);

        expect(resolveForm($form)->module('crops')->baseChanged)->toBe(! $sameBase)
            ->and(resolveForm($form)->module('household')->baseChanged)->toBeFalse();
    })->with([
        'made from the current content' => [true],
        'made from earlier content' => [false],
    ]);

    it('resolves an owner\'s own module at its position, and never another owner\'s', function () {
        $template = importedTemplate();
        $team = Team::factory()->create();
        $otherTeam = Team::factory()->create();
        $form = formOf($template, $team);
        $other = formOf($template, $otherTeam);

        formOwnModule($template, $team, 'team_extra', [['name' => 'team_question']], $form, position: 2);
        // A selection that names another owner's module, however it came to be stored.
        formOwnModule($template, $otherTeam, 'their_extra', [['name' => 'their_question']], $other, position: 1);
        FormModule::factory()->create(['form_id' => $form->id, 'module_id' => Module::query()->where('key', 'their_extra')->sole()->id, 'position' => 1]);

        $definition = resolveForm($form);

        expect(resolvedModules($form))->toBe(['household', 'team_extra (own)', 'crops', 'livelihoods', 'closing'])
            ->and(resolvedNames($form, 'team_extra'))->toBe(['team_question'])
            ->and($definition->questionNames())->not->toContain('their_question')
            ->and(resolvedModules($other))->toBe(['their_extra (own)', 'household', 'crops', 'livelihoods', 'closing'])
            ->and(resolveForm($other)->questionNames())->not->toContain('team_question');
    });
});

describe('rows', function () {
    it('gives every live row of the form in form order', function () {
        $template = importedTemplate();
        $form = formOf($template);
        DB::table('odk_survey_rows')->where('id', baseRow($template, 'photo')->id)->update(['retired_at' => now()]);

        expect(array_map(fn (ResolvedRow $row): string => "{$row->moduleKey}:{$row->name}", resolveForm($form)->rows))->toBe([
            'household:hh_group', 'household:respondent_name', 'household:hh_size', 'household:n_children', 'household:region',
            'household:district', 'household:village', 'household:farm', 'household:location', 'household:__end:hh_group',
            'crops:crop_rep', 'crops:crop', 'crops:area', 'crops:crop_uses', 'crops:plot_rep', 'crops:plot_name', 'crops:plot_trees',
            'crops:__end:plot_rep', 'crops:__end:crop_rep',
            'livelihoods:livelihoods_note', 'livelihoods:income', 'livelihoods:asset_rep', 'livelihoods:asset_name',
            'livelihoods:asset_count', 'livelihoods:__end:asset_rep',
            'closing:hh_label', 'closing:end_note',
        ]);
    });

    it('flags a closing row and gives it no text', function () {
        $definition = resolveForm(formOf(importedTemplate()));
        $closing = array_values(array_filter($definition->rows, fn (ResolvedRow $row): bool => $row->isClosing));

        expect(array_map(fn (ResolvedRow $row): string => $row->name, $closing))->toBe(['__end:hh_group', '__end:plot_rep', '__end:crop_rep', '__end:asset_rep'])
            ->and(array_map(fn (ResolvedRow $row): array => $row->texts, $closing))->toBe([[], [], [], []])
            ->and($definition->row('hh_group')->isClosing)->toBeFalse()
            ->and($definition->questionNames())->not->toContain('__end:hh_group');
    });

    it('carries a row\'s type, path, columns and other columns, a zero included', function () {
        $definition = resolveForm(formOf(importedTemplate()));
        $size = $definition->row('hh_size');
        $district = $definition->row('district');

        expect($size->columns)->toBe([
            'relevant' => null, 'constraint' => '. >= 0 and . <= 50', 'calculation' => null, 'required' => 'yes', 'read_only' => null,
            'default' => '0', 'repeat_count' => null, 'appearance' => null, 'parameters' => null, 'choice_filter' => null, 'trigger' => null,
        ])
            ->and($size->path)->toBe('/hh_group')
            ->and($size->baseType)->toBe('integer')
            ->and($district->type)->toBe('select_one district')
            ->and($district->baseType)->toBe('select_one')
            ->and($district->columns['choice_filter'])->toBe('region=${region}')
            ->and($definition->row('plot_trees')->path)->toBe('/crop_rep/plot_rep')
            ->and($definition->row('plot_trees')->columns['default'])->toBe('0')
            ->and($definition->row('respondent_name')->extra)->toEqual([['header' => 'bind::odk:length', 'value' => '80']])
            ->and($definition->row('village')->attachmentName)->toBe('villages.csv');
    });
});

describe('lists', function () {
    it('gives each list the form uses once, by id, with the template\'s choices in template order', function () {
        $template = importedTemplate();
        $closing = ModuleVariant::query()->where('module_id', baseModule($template, 'closing')->id)->sole();
        SurveyRow::factory()->select(baseList($template, 'region'))->create(['module_variant_id' => $closing->id, 'name' => 'region_again']);
        ChoiceList::factory()->create(['template_id' => $template->id, 'list_name' => 'unused']);
        $form = formOf($template);

        $definition = resolveForm($form);
        $ids = array_map(fn (string $name): int => baseList($template, $name)->id, ['region', 'district', 'crop_list', 'crop_use', 'income_src']);

        expect(array_keys($definition->lists))->toBe($ids)
            ->and($definition->row('region')->listId)->toBe($ids[0])
            ->and($definition->row('region_again')->listId)->toBe($ids[0])
            ->and($definition->lists[$ids[0]]->listName)->toBe('region')
            ->and($definition->lists[$ids[0]]->retired)->toBeFalse()
            ->and($definition->lists[$ids[0]]->ownedByOwner)->toBeFalse()
            ->and(resolvedChoices($form, 'crop_list'))->toBe(['maize', 'beans', 'millet'])
            ->and(resolvedChoices($form, 'income_src'))->toBe(['farm', 'trade', 'wage']);
    });

    it('keeps two choices of one name apart by their cascade filter', function () {
        $definition = resolveForm($form = formOf(importedTemplate()));
        $district = $definition->list('district');

        expect(resolvedChoices($form, 'district'))->toBe(['upper|north', 'central|north', 'central|south', 'lower|south'])
            ->and($district->extraFields)->toBe(['region'])
            ->and($district->choices[2]->extra)->toEqual([['header' => 'region', 'value' => 'south']]);
    });

    it('leaves out the choices an owner hides, for that owner only, and reports them (L07)', function () {
        $template = importedTemplate();
        $team = Team::factory()->create();
        $form = formOf($template, $team);
        $other = formOf($template);
        $maize = baseChoice($template, 'crop_list', 'maize');
        HiddenChoice::factory()->create(['owner_id' => $team->id, 'choice_id' => $maize->id]);

        expect(resolvedChoices($form, 'crop_list'))->toBe(['beans', 'millet'])
            ->and(resolveForm($form)->list('crop_list')->hidden)->toBe([['id' => $maize->id, 'name' => 'maize', 'filterKey' => '']])
            ->and(resolvedChoices($other, 'crop_list'))->toBe(['maize', 'beans', 'millet'])
            ->and(resolveForm($other)->list('crop_list')->hidden)->toBe([]);
    });

    it('puts an owner\'s choices after the template\'s in the owner\'s order, for that owner only (L06, F19)', function () {
        $template = importedTemplate();
        $team = Team::factory()->create();
        $form = formOf($template, $team);
        $other = formOf($template);
        $list = baseList($template, 'crop_list');
        // Positions that would sort before the template's choices.
        Choice::factory()->ownedBy($team)->create(['choice_list_id' => $list->id, 'name' => 'sorghum', 'position' => 1]);
        Choice::factory()->ownedBy($team)->create(['choice_list_id' => $list->id, 'name' => 'cassava', 'position' => 0]);

        $choices = resolveForm($form)->list('crop_list')->choices;

        expect(resolvedChoices($form, 'crop_list'))->toBe(['maize', 'beans', 'millet', 'cassava', 'sorghum'])
            ->and(array_map(fn (ResolvedChoice $choice): string => $choice->origin, $choices))
            ->toBe([ResolvedText::TEMPLATE, ResolvedText::TEMPLATE, ResolvedText::TEMPLATE, ResolvedText::OWNER, ResolvedText::OWNER])
            ->and(resolvedChoices($other, 'crop_list'))->toBe(['maize', 'beans', 'millet']);
    });

    it('skips a retired choice of a live list', function () {
        $template = importedTemplate();
        $form = formOf($template);
        DB::table('odk_choices')->where('id', baseChoice($template, 'crop_use', 'feed')->id)->update(['retired_at' => now()]);

        expect(resolvedChoices($form, 'crop_use'))->toBe(['food', 'sale'])
            ->and(resolveForm($form)->list('crop_use')->hidden)->toBe([]);
    });

    it('keeps a retired list whole for a live row that still uses it', function () {
        $template = importedTemplate();
        $form = formOf($template);
        $list = baseList($template, 'crop_use');
        DB::table('odk_choice_lists')->where('id', $list->id)->update(['retired_at' => now()]);
        DB::table('odk_choices')->where('choice_list_id', $list->id)->update(['retired_at' => now()]);

        $definition = resolveForm($form);

        expect($definition->row('crop_uses')->listId)->toBe($list->id)
            ->and($definition->lists[$list->id]->retired)->toBeTrue()
            ->and(resolvedChoices($form, 'crop_use'))->toBe(['food', 'sale', 'feed']);
    });
});

describe('text', function () {
    it('gives the template\'s text in each language', function () {
        $form = formOf(importedTemplate());
        $label = resolveForm($form)->row('district')->text(TextField::Label, 'fr-SN');

        expect(resolvedText($form, 'respondent_name', 'en'))->toBe('Name of the respondent')
            ->and(resolvedText($form, 'respondent_name', 'fr'))->toBe('Nom du répondant')
            ->and(resolvedText($form, 'respondent_name', 'fr-SN'))->toBe('Nom de la personne interrogée')
            ->and(resolvedText($form, 'hh_size', 'en', TextField::ConstraintMessage))->toBe('Between 0 and 50')
            ->and(resolvedText($form, 'livelihoods_note', 'fr', TextField::Image))->toBe('logo.png')
            ->and($label->text)->toBe('Département')
            ->and($label->origin)->toBe(ResolvedText::TEMPLATE)
            ->and($label->stale)->toBeFalse()
            ->and(resolveForm($form)->list('region')->choices[0]->text(TextField::Label, 'en')?->text)->not->toBeNull();
    });

    it('puts an owner\'s text before the template\'s in that language, for that owner only (L40, L69)', function () {
        $template = importedTemplate();
        $form = formOf($template);
        $other = formOf($template);
        setOwnerText($form, baseRow($template, 'region'), 'fr', 'Zone');
        setOwnerText($form, baseChoice($template, 'crop_list', 'maize'), 'en', 'Corn');

        $definition = resolveForm($form);
        $maize = $definition->list('crop_list')->choices[0];

        expect($definition->row('region')->text(TextField::Label, 'fr'))->toEqual(new ResolvedText('Zone', ResolvedText::OWNER))
            ->and(resolvedText($form, 'region', 'en'))->toBe('Region')
            ->and(resolvedText($form, 'region', 'fr-SN'))->toBe('Région')
            ->and($maize->text(TextField::Label, 'en'))->toEqual(new ResolvedText('Corn', ResolvedText::OWNER))
            ->and(resolvedText($other, 'region', 'fr'))->toBe('Région')
            ->and(resolveForm($other)->list('crop_list')->choices[0]->text(TextField::Label, 'en')->origin)->toBe(ResolvedText::TEMPLATE);
    });

    it('never fills a language from another (L40)', function () {
        $template = importedTemplate();
        $team = Team::factory()->create();
        $form = formOf($template, $team);
        OwnerLanguage::factory()->create(['owner_id' => $team->id, 'language_id' => languageId('es'), 'position' => 1]);
        OwnerLanguage::factory()->create(['owner_id' => $team->id, 'language_id' => languageId('fr-SN'), 'position' => 2]);

        $definition = resolveForm($form);

        // The template has no Spanish at all, and no `fr-SN` hint for `hh_size` though it has one in `en` and `fr`.
        expect(array_keys($definition->row('region')->texts[TextField::Label->value]))->toBe(['fr-SN'])
            ->and($definition->row('hh_size')->texts)->not->toHaveKey(TextField::Hint->value)
            ->and($definition->row('region')->text(TextField::Label, 'es'))->toBeNull()
            ->and(array_keys($definition->list('region')->choices[0]->texts[TextField::Label->value]))->toBe(['fr-SN']);
    });
});

describe('languages', function () {
    it('uses the template\'s languages, the default first and the rest by tag, when the owner chose none (L86)', function () {
        $template = importedTemplate();
        $form = formOf($template);

        // `es` is installed and the template has no text in it.
        expect(resolveForm($form)->languageTags())->toBe(['en', 'fr', 'fr-SN'])
            ->and(resolveForm($form)->defaultLanguage->tag)->toBe('en')
            ->and(resolveForm($form)->defaultLanguageAvailable)->toBeTrue();

        DB::table('odk_templates')->where('id', $template->id)->update(['default_language_id' => languageId('fr-SN')]);

        expect(resolveForm($form)->languageTags())->toBe(['fr-SN', 'en', 'fr'])
            ->and(resolveForm($form)->defaultLanguage->id)->toBe(languageId('fr-SN'));
    });

    it('uses the owner\'s languages in the owner\'s order, for that owner only (L86)', function () {
        $template = importedTemplate();
        $team = Team::factory()->create();
        $form = formOf($template, $team);
        $other = formOf($template);
        OwnerLanguage::factory()->create(['owner_id' => $team->id, 'language_id' => languageId('fr'), 'position' => 1]);
        OwnerLanguage::factory()->create(['owner_id' => $team->id, 'language_id' => languageId('en'), 'position' => 2]);

        expect(resolveForm($form)->languageTags())->toBe(['fr', 'en'])
            ->and(resolveForm($form)->defaultLanguage->tag)->toBe('en')
            ->and(resolveForm($form)->defaultLanguageAvailable)->toBeTrue()
            ->and(resolveForm($other)->languageTags())->toBe(['en', 'fr', 'fr-SN']);
    });

    it('makes the owner\'s first language the default when the template\'s is not one of them', function () {
        $template = importedTemplate();
        $team = Team::factory()->create();
        $form = formOf($template, $team);
        OwnerLanguage::factory()->create(['owner_id' => $team->id, 'language_id' => languageId('fr-SN'), 'position' => 1]);
        OwnerLanguage::factory()->create(['owner_id' => $team->id, 'language_id' => languageId('fr'), 'position' => 2]);

        expect(resolveForm($form)->defaultLanguage->tag)->toBe('fr-SN')
            ->and(resolveForm($form)->defaultLanguageAvailable)->toBeFalse();
    });
});

describe('settings', function () {
    it('gives the template\'s settings with the form\'s own title and id, without version or default language', function () {
        $template = importedTemplate();
        $form = formOf($template);

        $definition = resolveForm($form);

        expect($template->settings)->toHaveKeys(['version', 'default_language'])
            ->and($definition->settings)->toEqual([
                'form_title' => $form->title,
                'form_id' => $form->central_form_id,
                'instance_name' => 'concat(${respondent_name}, " - ", ${region})',
                // The template's lists repeat a choice name per region, which ODK Central accepts only with this.
                'allow_choice_duplicates' => 'yes',
            ])
            ->and($definition->settings['form_id'])->not->toBe('synthetic_household_survey')
            ->and($definition->title)->toBe($form->title)
            ->and($definition->centralFormId)->toBe($form->central_form_id)
            ->and($definition->instanceNameDropped)->toBeFalse()
            ->and([$definition->formId, $definition->ownerId, $definition->templateId, $definition->templateRevisionId])
            ->toBe([$form->id, $form->owner_id, $template->id, $template->current_revision_id]);
    });

    it('drops the instance name when a question it names is not in the form', function () {
        $template = importedTemplate();
        $form = formWithoutModules(formOf($template), 'household');
        $other = formOf($template);

        $definition = resolveForm($form);

        expect($definition->settings)->not->toHaveKey('instance_name')
            ->and($definition->instanceNameDropped)->toBeTrue()
            ->and(resolveForm($other)->instanceNameDropped)->toBeFalse();
    });
});

describe('attachments', function () {
    it('gives only the files the form refers to', function () {
        $template = importedTemplate();
        $form = formOf($template);

        $attachments = resolveForm($form)->attachments;

        expect(array_keys($attachments))->toBe(['villages.csv', 'farms.csv', 'logo.png'])
            ->and($attachments['villages.csv']->referencedBy)->toBe(['village'])
            ->and($attachments['logo.png']->referencedBy)->toBe(['livelihoods_note'])
            ->and($attachments['villages.csv']->attachmentId)->toBe(TemplateAttachment::query()->where('name', 'villages.csv')->sole()->id);

        formWithoutModules($form, 'household');

        expect(array_keys(resolveForm($form)->attachments))->toBe(['logo.png']);
    });

    it('says a file is available once it is stored', function () {
        $template = importedTemplate();
        $form = formOf($template);
        $villages = TemplateAttachment::query()->where('template_id', $template->id)->where('name', 'villages.csv')->sole();

        expect(resolveForm($form)->attachments['villages.csv']->available)->toBeFalse();

        StoredFiles::store($villages, TemplateAttachment::FILE_COLLECTION, 'villages.csv', "name,label,district\nv1,Village 1,upper\n");

        $attachments = resolveForm($form)->attachments;

        expect($attachments['villages.csv']->source)->toBe(AttachmentSource::File)
            ->and($attachments['villages.csv']->available)->toBeTrue()
            ->and($attachments['logo.png']->available)->toBeFalse();
    });

    it('resolves the list of a choice list source, and never says an entity list is available', function () {
        $template = importedTemplate();
        $list = ChoiceList::factory()->create(['template_id' => $template->id, 'list_name' => 'village_list']);
        Choice::factory()->create(['choice_list_id' => $list->id, 'name' => 'v1']);
        DB::table('odk_template_attachments')->where('template_id', $template->id)->where('name', 'villages.csv')
            ->update(['source' => AttachmentSource::ChoiceList->value, 'choice_list_id' => $list->id]);
        DB::table('odk_template_attachments')->where('template_id', $template->id)->where('name', 'farms.csv')
            ->update(['source' => AttachmentSource::EntityList->value, 'entity_list_name' => 'farms']);
        $form = formOf($template);

        $definition = resolveForm($form);

        expect($definition->attachments['villages.csv']->source)->toBe(AttachmentSource::ChoiceList)
            ->and($definition->attachments['villages.csv']->listId)->toBe($list->id)
            ->and($definition->attachments['villages.csv']->available)->toBeTrue()
            ->and(resolvedChoices($form, 'village_list'))->toBe(['v1'])
            ->and($definition->attachments['farms.csv']->source)->toBe(AttachmentSource::EntityList)
            ->and($definition->attachments['farms.csv']->entityListName)->toBe('farms')
            ->and($definition->attachments['farms.csv']->available)->toBeFalse();
    });

    it('describes a file no definition names', function () {
        $template = importedTemplate();
        DB::table('odk_survey_rows')->where('id', baseRow($template, 'village')->id)->update(['attachment_name' => 'undefined.csv']);

        $attachment = resolveForm(formOf($template))->attachments['undefined.csv'];

        expect($attachment->source)->toBeNull()
            ->and($attachment->attachmentId)->toBeNull()
            ->and($attachment->available)->toBeFalse()
            ->and($attachment->referencedBy)->toBe(['village']);
    });
});

describe('mappings', function () {
    it('maps the root and each repeat to the tables the import made', function () {
        $definition = resolveForm(formOf(importedTemplate()));

        expect(array_map(fn (ResolvedMapping $mapping): array => [$mapping->dataTableName, $mapping->origin, $mapping->ownerRepeat, $mapping->tableOwnerId], $definition->mappings))->toBe([
            '' => ['synthetic_household_survey', ResolvedMapping::TEMPLATE, false, null],
            '/crop_rep' => ['synthetic_household_survey_crop_rep', ResolvedMapping::TEMPLATE, false, null],
            '/crop_rep/plot_rep' => ['synthetic_household_survey_plot_rep', ResolvedMapping::TEMPLATE, false, null],
            '/asset_rep' => ['synthetic_household_survey_asset_rep', ResolvedMapping::TEMPLATE, false, null],
        ]);
    });

    it('lands each question that holds an answer at its nearest repeat, with the variable it has', function () {
        $definition = resolveForm(formOf(importedTemplate()));
        $names = fn (string $path): array => array_map(fn (ResolvedVariable $variable): string => $variable->name, $definition->mappings[$path]->variables);
        $variables = collect($definition->mappings)->flatMap(fn (ResolvedMapping $mapping): array => $mapping->variables);
        $stored = DB::table('odk_variables')->where('data_table_id', $definition->mappings['/crop_rep']->dataTableId)->pluck('id', 'name')->all();

        // No group, repeat or note: `hh_group`, `crop_rep`, `livelihoods_note` and `end_note` hold no answer.
        expect($names(''))->toBe(['respondent_name', 'hh_size', 'n_children', 'region', 'district', 'village', 'farm', 'location', 'photo', 'income', 'hh_label'])
            ->and($names('/crop_rep'))->toBe(['crop', 'area', 'crop_uses'])
            ->and($names('/crop_rep/plot_rep'))->toBe(['plot_name', 'plot_trees'])
            ->and($names('/asset_rep'))->toBe(['asset_name', 'asset_count'])
            ->and($variables->every(fn (ResolvedVariable $variable): bool => $variable->variableId !== null && $variable->shared && ! $variable->conflicts()))->toBeTrue()
            ->and(collect($definition->mappings['/crop_rep']->variables)->mapWithKeys(fn (ResolvedVariable $variable): array => [$variable->name => $variable->variableId])->all())->toEqual($stored)
            ->and($definition->mappings['/crop_rep']->variables[0]->type)->toBe('select_one')
            ->and($definition->mappings['/crop_rep']->variables[0]->listId)->toBe($definition->list('crop_list')->id);
    });

    it('describes an owner\'s own question and repeat for the build to make', function () {
        $template = importedTemplate();
        $team = Team::factory()->create();
        $form = formOf($template, $team);
        $other = formOf($template);
        formOwnModule($template, $team, 'team_extra', [
            ['name' => 'team_question', 'type' => 'integer'],
            ['name' => 'team_rep', 'type' => 'begin repeat'],
            ['name' => 'team_item', 'path' => '/team_rep'],
            ['name' => '__end:team_rep', 'type' => 'end repeat'],
        ], $form, position: 5);

        $definition = resolveForm($form);
        $question = collect($definition->mappings['']->variables)->firstWhere('name', 'team_question');

        expect($question)->toEqual(new ResolvedVariable('team_question', 'integer', null, null, false, null))
            ->and($definition->mappings['/team_rep']->ownerRepeat)->toBeTrue()
            ->and($definition->mappings['/team_rep']->dataTableId)->toBeNull()
            ->and($definition->mappings['/team_rep']->origin)->toBeNull()
            ->and($definition->mappings['/team_rep']->variables)->toEqual([new ResolvedVariable('team_item', 'text', null, null, false, null)])
            ->and($definition->mappings['/crop_rep']->ownerRepeat)->toBeFalse()
            ->and(resolveForm($other)->mappings)->not->toHaveKey('/team_rep');
    });
});

describe('reading', function () {
    it('writes nothing', function () {
        $template = importedTemplate();
        $team = Team::factory()->create();
        $form = formOf($template, $team);
        HiddenChoice::factory()->create(['owner_id' => $team->id, 'choice_id' => baseChoice($template, 'crop_list', 'maize')->id]);
        setOwnerText($form, baseRow($template, 'region'), 'fr', 'Zone');
        $this->travel(1)->hours();
        $tables = [...IMPORT_CONTENT_TABLES, 'odk_owner_languages', 'odk_form_builds', 'odk_operations'];
        $before = contentSnapshot($tables);

        app(FormResolver::class)->resolve($form->refresh());

        expect(contentSnapshot($tables))->toBe($before);
    });

    it('runs the same number of queries whatever the number of rows, choices and texts', function () {
        $template = importedTemplate();
        $team = Team::factory()->create();
        $form = formOf($template, $team);
        HiddenChoice::factory()->create(['owner_id' => $team->id, 'choice_id' => baseChoice($template, 'crop_use', 'feed')->id]);
        setOwnerText($form, baseRow($template, 'region'), 'fr', 'Zone');
        $small = resolveQueryCount($form);

        $list = baseList($template, 'crop_list');
        $choices = Choice::factory()->count(200)->create(['choice_list_id' => $list->id, 'position' => 10]);
        $closing = ModuleVariant::query()->where('module_id', baseModule($template, 'closing')->id)->sole();
        $rows = SurveyRow::factory()->count(50)->create(['module_variant_id' => $closing->id, 'position' => 10]);
        $text = fn (string $type, int $id, ?int $ownerId): array => [
            'item_type' => $type, 'item_id' => $id, 'field' => TextField::Label->value, 'language_id' => languageId('en'), 'owner_id' => $ownerId,
            'text' => "Text {$id}", 'source_hash' => null, 'created_at' => now(), 'updated_at' => now(),
        ];
        DB::table('odk_texts')->insert([
            ...$choices->map(fn (Choice $choice): array => $text(MorphAliases::aliasFor(Choice::class), $choice->id, null))->all(),
            ...$rows->map(fn (SurveyRow $row): array => $text(MorphAliases::aliasFor(SurveyRow::class), $row->id, null))->all(),
            ...$rows->map(fn (SurveyRow $row): array => $text(MorphAliases::aliasFor(SurveyRow::class), $row->id, $team->id))->all(),
        ]);
        HiddenChoice::factory()->count(20)->sequence(fn ($sequence): array => ['choice_id' => $choices[$sequence->index]->id])->create(['owner_id' => $team->id]);

        $definition = resolveForm($form);

        expect($definition->list('crop_list')->choices)->toHaveCount(183)
            ->and($definition->rowsOf('closing'))->toHaveCount(52)
            ->and($definition->rowsOf('closing')[2]->text(TextField::Label, 'en')->origin)->toBe(ResolvedText::OWNER)
            ->and(resolveQueryCount($form))->toBe($small);
    });
});

describe('access', function () {
    it('is guarded as a view of the owner\'s forms', function (string $action, string $returns) {
        $form = formOf(importedTemplate());

        expectGuarded(fn (Actor $by) => expect(app($action)->handle($by, $form))->toBeInstanceOf($returns), Ability::FormsManage, $form, Access::View);
    })->with([
        'resolving' => [ResolveFormDefinition::class, FormDefinition::class],
        'validating' => [ValidateFormDefinition::class, FormValidation::class],
    ]);

    it('still resolves the form of an inactive owner', function () {
        $template = importedTemplate();
        $team = Team::factory()->create();
        $form = formOf($template, $team);
        $team->forceFill(['archived_at' => now()])->save();

        $definition = app(ResolveFormDefinition::class)->handle(asSystem(), $form);

        expect($definition->ownerId)->toBe($team->id)
            ->and($definition->modules)->toHaveCount(4)
            ->and(app(ValidateFormDefinition::class)->handle(asSystem(), $form)->definition->formId)->toBe($form->id);
    });
});
