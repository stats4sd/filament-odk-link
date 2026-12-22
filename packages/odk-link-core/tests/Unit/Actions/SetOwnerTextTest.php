<?php

/*
 * L40, L69, L71, L81, F12, F13, F33 and A4: an owner's wording of one text takes precedence over the
 * template's in that language, is seen by no other owner, never fills another language, and is flagged
 * when the text it was written against has changed since, whichever of the two was written first.
 */

use Stats4sd\OdkLink\Core\Actions\SetOwnerLanguages;
use Stats4sd\OdkLink\Core\Actions\SetOwnerText;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedChoice;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedText;
use Stats4sd\OdkLink\Core\Forms\DefinitionProblem;
use Stats4sd\OdkLink\Core\Forms\ProblemCode;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

/** The row of `hh_size` in the survey sheet of `template-v1.xlsx`. */
const HH_SIZE_SHEET_ROW = 4;

beforeEach(function () {
    prepareImports();

    $this->template = importedTemplate();
    $this->team = Team::factory()->create();
    $this->form = formOf($this->template, $this->team);
    $this->otherTeam = Team::factory()->create();
    $this->otherForm = formOf($this->template, $this->otherTeam);
});

/** The form's text of a question in a language, with its origin and whether it is stale. */
function resolvedTextOf(Form $form, string $question, string $tag, TextField $field = TextField::Label): ?ResolvedText
{
    return resolveForm($form)->row($question)?->text($field, $tag);
}

/** The label the form shows for a choice of a list in a language, or null when it shows none. */
function resolvedChoiceLabel(Form $form, string $listName, string $name, string $tag): ?string
{
    $choice = array_find(resolveForm($form)->list($listName)?->choices ?? [], fn (ResolvedChoice $choice): bool => $choice->name === $name);

    return $choice?->text(TextField::Label, $tag)?->text;
}

/** @return array<string, list<string>> Item => the languages validation says its label is missing in. */
function missingLabels(Form $form): array
{
    return collect(validateForm($form)->of(ProblemCode::LabelMissing))
        ->mapWithKeys(fn (DefinitionProblem $problem): array => [$problem->params['item'] => $problem->params['languages']])
        ->all();
}

/** @param  list<string>  $tags */
function chooseLanguages(Team $team, array $tags): void
{
    app(SetOwnerLanguages::class)->handle(asSystem(), $team, array_map(languageId(...), $tags));
}

/** Imports a copy of `template-v1.xlsx` with the English label of `hh_size` changed, or only re-saved when null. */
function reimportWithHouseholdSizeLabel(mixed $template, ?string $label): void
{
    $copy = WorkbookEditor::open(workbookPath('template-v1.xlsx'));

    if ($label !== null) {
        $copy->set('survey', 'label::English (en)', HH_SIZE_SHEET_ROW, $label);
    }

    expect(importWorkbook($template, $copy->save())->status)->toBe(OperationStatus::Succeeded);
}

it('is guarded as a change to the texts of the form', function () {
    $row = baseRow($this->template, 'hh_size');
    $french = Language::query()->where('tag', 'fr')->sole();

    expectGuarded(
        fn (Actor $by) => app(SetOwnerText::class)->handle($by, $this->form, $row, TextField::Label, $french, 'Taille du ménage'),
        Ability::TextsManage,
        $this->form,
        Access::Change,
    );
});

it('refuses an item that is not this owner\'s to word, and writes nothing', function (Closure $item) {
    $item = $item($this->template, $this->otherTeam);
    $before = ownerRows();

    expect(fn () => setOwnerText($this->form, $item, 'en', 'Ours now'))->toThrow(OwnerMismatch::class)
        ->and(ownerRows())->toBe($before);
})->with([
    'a question of another template' => [fn () => baseRow(importedTemplate('template-v2.xlsx'), 'hh_size')],
    'a choice of another template' => [fn () => baseChoice(importedTemplate('template-v2.xlsx'), 'region', 'north')],
    'another owner\'s own choice' => [fn ($template, Team $other) => Choice::factory()->create(['choice_list_id' => baseList($template, 'region')->id, 'owner_id' => $other->id])],
    'a question of another owner\'s replacement' => [fn ($template, Team $other) => SurveyRow::factory()->create([
        'module_variant_id' => ModuleVariant::factory()->replacementFor($other)->create(['module_id' => baseModule($template, 'household')->id])->id,
    ])],
]);

it('refuses the row that closes a group', function () {
    $closing = baseRow($this->template, '__end:hh_group');
    $before = ownerRows();

    expect(fn () => setOwnerText($this->form, $closing, 'en', 'End'))->toThrow(InvalidArgumentException::class)
        ->and(ownerRows())->toBe($before);
});

it('shows the owner\'s text in that language in its own form, and in no other language or form', function () {
    $stored = setOwnerText($this->form, baseRow($this->template, 'hh_size'), 'fr', 'Taille du ménage');

    $text = resolvedTextOf($this->form, 'hh_size', 'fr');

    expect($stored?->only(['owner_id', 'text']))->toBe(['owner_id' => $this->team->id, 'text' => 'Taille du ménage'])
        ->and($text?->text)->toBe('Taille du ménage')
        ->and($text?->origin)->toBe(ResolvedText::OWNER)
        ->and(resolvedText($this->form, 'hh_size', 'en'))->toBe('How many people live here?')
        ->and(resolvedText($this->form, 'hh_size', 'fr-SN'))->toBe('Combien de personnes vivent dans la concession ?')
        ->and(resolvedTextOf($this->otherForm, 'hh_size', 'fr')?->text)->toBe('Combien de personnes vivent ici ?')
        ->and(resolvedTextOf($this->otherForm, 'hh_size', 'fr')?->origin)->toBe(ResolvedText::TEMPLATE);
});

it('words a hint without touching the label', function () {
    setOwnerText($this->form, baseRow($this->template, 'hh_size'), 'en', 'Everyone, children too', TextField::Hint);

    expect(resolvedText($this->form, 'hh_size', 'en', TextField::Hint))->toBe('Everyone, children too')
        ->and(resolvedText($this->form, 'hh_size', 'en'))->toBe('How many people live here?')
        ->and(resolvedText($this->otherForm, 'hh_size', 'en', TextField::Hint))->toBe('Count everyone who sleeps here');
});

it('words a choice for this owner only', function () {
    setOwnerText($this->form, baseChoice($this->template, 'region', 'north'), 'en', 'Northern region');

    expect(resolvedChoiceLabel($this->form, 'region', 'north', 'en'))->toBe('Northern region')
        ->and(resolvedChoiceLabel($this->form, 'region', 'north', 'fr'))->toBe('Nord')
        ->and(resolvedChoiceLabel($this->form, 'region', 'south', 'en'))->toBe('South')
        ->and(resolvedChoiceLabel($this->otherForm, 'region', 'north', 'en'))->toBe('North');
});

it('returns to the template\'s text when the owner\'s is removed', function () {
    $row = baseRow($this->template, 'hh_size');
    setOwnerText($this->form, $row, 'fr', 'Taille du ménage');
    clearStale($this->form);

    $returned = setOwnerText($this->form, $row, 'fr', null);

    expect($returned)->toBeNull()
        ->and(Text::query()->where('owner_id', $this->team->id)->count())->toBe(0)
        ->and(resolvedTextOf($this->form, 'hh_size', 'fr')?->text)->toBe('Combien de personnes vivent ici ?')
        ->and(resolvedTextOf($this->form, 'hh_size', 'fr')?->origin)->toBe(ResolvedText::TEMPLATE)
        ->and(staleReasons($this->form))->toBe([$this->form->id => MarkFormsStale::OWNER_TEXT]);
});

it('writes and marks nothing when there is no owner text to remove', function () {
    $before = ownerRows();

    expect(setOwnerText($this->form, baseRow($this->template, 'hh_size'), 'fr', null))->toBeNull()
        ->and(ownerRows())->toBe($before);
});

it('keeps an empty string as the owner\'s blank, which validation reports as a missing label', function () {
    expect(missingLabels($this->form))->toBe([]);

    setOwnerText($this->form, baseRow($this->template, 'hh_size'), 'fr', '');

    $text = resolvedTextOf($this->form, 'hh_size', 'fr');

    expect($text?->text)->toBe('')
        ->and($text?->origin)->toBe(ResolvedText::OWNER)
        ->and(missingLabels($this->form))->toBe(['hh_size' => ['fr']])
        ->and(validateForm($this->form)->passes())->toBeFalse()
        ->and(missingLabels($this->otherForm))->toBe([]);
});

it('never fills a language from another: a language without template text needs the owner\'s', function () {
    chooseLanguages($this->team, ['en', 'es']);
    $row = baseRow($this->template, 'hh_size');

    expect(resolvedTextOf($this->form, 'hh_size', 'es'))->toBeNull()
        ->and(missingLabels($this->form))->toHaveKey('hh_size', ['es'])
        ->and(missingLabels($this->form))->toHaveKey('region/north', ['es']);

    setOwnerText($this->form, $row, 'es', '¿Cuántas personas viven aquí?');

    expect(resolvedText($this->form, 'hh_size', 'es'))->toBe('¿Cuántas personas viven aquí?')
        ->and(missingLabels($this->form))->not->toHaveKey('hh_size')
        ->and(missingLabels($this->form))->toHaveKey('region/north', ['es']);
});

it('records the hash of the text it was written against', function (string $question, TextField $field, string $tag, ?string $source) {
    $stored = setOwnerText($this->form, baseRow($this->template, $question), $tag, 'The owner\'s wording', $field);

    expect($stored?->source_hash)->toBe($source === null ? null : hash('sha256', $source));
})->with([
    'the template\'s text in the same language' => ['hh_size', TextField::Label, 'fr', 'Combien de personnes vivent ici ?'],
    'the default language\'s when the template has none in that language' => ['hh_size', TextField::Hint, 'fr-SN', 'Count everyone who sleeps here'],
    'the default language\'s for a language the template does not have' => ['hh_size', TextField::Label, 'es', 'How many people live here?'],
    'nothing when the template has no such text at all' => ['n_children', TextField::Hint, 'fr', null],
]);

it('writes and marks nothing when the same text is saved again', function () {
    $row = baseRow($this->template, 'hh_size');
    setOwnerText($this->form, $row, 'fr', 'Taille du ménage');
    clearStale($this->form);
    $before = ownerRows();
    $this->travel(1)->hours();

    $stored = setOwnerText($this->form, $row, 'fr', 'Taille du ménage');

    expect($stored?->text)->toBe('Taille du ménage')
        ->and(ownerRows())->toBe($before)
        ->and(staleReasons($this->form))->toBe([$this->form->id => null]);
});

it('marks this form as changed by its owner\'s text, and no other team\'s form', function () {
    setOwnerText($this->form, baseRow($this->template, 'hh_size'), 'fr', 'Taille du ménage');

    expect(staleReasons($this->form, $this->otherForm))->toBe([
        $this->form->id => MarkFormsStale::OWNER_TEXT,
        $this->otherForm->id => null,
    ]);
});

it('marks the form again when the wording changes', function () {
    $row = baseRow($this->template, 'hh_size');
    setOwnerText($this->form, $row, 'fr', 'Taille du ménage');
    clearStale($this->form);

    setOwnerText($this->form, $row, 'fr', 'Taille de la concession');

    expect(resolvedText($this->form, 'hh_size', 'fr'))->toBe('Taille de la concession')
        ->and(staleReasons($this->form))->toBe([$this->form->id => MarkFormsStale::OWNER_TEXT]);
});

describe('staleness', function () {
    it('is not stale when written', function () {
        setOwnerText($this->form, baseRow($this->template, 'hh_size'), 'en', 'Household size');

        expect(resolvedTextOf($this->form, 'hh_size', 'en')?->stale)->toBeFalse()
            ->and(validateForm($this->form)->of(ProblemCode::TextStale))->toBe([]);
    });

    it('flags the owner\'s text, and still uses it, once the template\'s text it was written against changes', function () {
        setOwnerText($this->form, baseRow($this->template, 'hh_size'), 'en', 'Household size');
        setOwnerText($this->form, baseRow($this->template, 'region'), 'en', 'Area');

        reimportWithHouseholdSizeLabel($this->template, 'How many people sleep here?');

        $text = resolvedTextOf($this->form, 'hh_size', 'en');
        $warnings = validateForm($this->form)->of(ProblemCode::TextStale);

        expect($text?->text)->toBe('Household size')
            ->and($text?->origin)->toBe(ResolvedText::OWNER)
            ->and($text?->stale)->toBeTrue()
            ->and(resolvedTextOf($this->form, 'region', 'en')?->stale)->toBeFalse()
            ->and(resolvedText($this->otherForm, 'hh_size', 'en'))->toBe('How many people sleep here?')
            ->and($warnings)->toHaveCount(1)
            ->and($warnings[0]->params)->toBe(['in' => 'module', 'name' => 'household', 'count' => 1])
            ->and($warnings[0]->isBlocking())->toBeFalse()
            ->and(validateForm($this->otherForm)->of(ProblemCode::TextStale))->toBe([]);
    });

    it('flags text in a language the template lacks when the default-language text it stands on changes', function () {
        chooseLanguages($this->team, ['en', 'es']);
        setOwnerText($this->form, baseRow($this->template, 'hh_size'), 'es', '¿Cuántas personas viven aquí?');

        expect(resolvedTextOf($this->form, 'hh_size', 'es')?->stale)->toBeFalse();

        reimportWithHouseholdSizeLabel($this->template, 'How many people sleep here?');

        expect(resolvedTextOf($this->form, 'hh_size', 'es')?->stale)->toBeTrue();
    });

    it('flags nothing after a re-saved workbook with the same content is imported', function () {
        setOwnerText($this->form, baseRow($this->template, 'hh_size'), 'en', 'Household size');
        setOwnerText($this->form, baseChoice($this->template, 'region', 'north'), 'fr', 'Le nord');

        reimportWithHouseholdSizeLabel($this->template, null);

        expect(resolvedTextOf($this->form, 'hh_size', 'en')?->stale)->toBeFalse()
            ->and(resolvedTextOf($this->form, 'hh_size', 'en')?->text)->toBe('Household size')
            ->and(validateForm($this->form)->of(ProblemCode::TextStale))->toBe([]);
    });

    it('flags an owner\'s text that was there before the template had any, once the template gains it', function () {
        $row = baseRow($this->template, 'n_children');
        $french = languageId('fr');
        Text::factory()->forItem($row)->hint()->ownedBy($this->team)->create(['language_id' => $french, 'text' => 'Les enfants seulement', 'source_hash' => null]);

        expect(resolvedTextOf($this->form, 'n_children', 'fr', TextField::Hint)?->stale)->toBeFalse();

        Text::factory()->forItem($row)->hint()->create(['language_id' => $french, 'text' => 'Moins de cinq ans révolus']);

        $text = resolvedTextOf($this->form, 'n_children', 'fr', TextField::Hint);

        expect($text?->text)->toBe('Les enfants seulement')
            ->and($text?->stale)->toBeTrue()
            ->and(validateForm($this->form)->of(ProblemCode::TextStale))->toHaveCount(1)
            ->and(resolvedText($this->otherForm, 'n_children', 'fr', TextField::Hint))->toBe('Moins de cinq ans révolus');
    });

    it('clears the flag when the same text is saved again, without marking the form', function () {
        $row = baseRow($this->template, 'hh_size');
        setOwnerText($this->form, $row, 'en', 'Household size');
        reimportWithHouseholdSizeLabel($this->template, 'How many people sleep here?');
        clearStale($this->form);

        $stored = setOwnerText($this->form, $row, 'en', 'Household size');

        expect($stored?->source_hash)->toBe(hash('sha256', 'How many people sleep here?'))
            ->and(resolvedTextOf($this->form, 'hh_size', 'en')?->stale)->toBeFalse()
            ->and(resolvedText($this->form, 'hh_size', 'en'))->toBe('Household size')
            ->and(staleReasons($this->form))->toBe([$this->form->id => null]);
    });
});
