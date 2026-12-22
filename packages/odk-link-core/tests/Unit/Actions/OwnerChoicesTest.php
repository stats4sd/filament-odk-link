<?php

/*
 * C4 design, section 5 (L06, L07, L08, L10, L75, F19, F35): an owner adds its own choices to a list of its
 * form and hides the template's, in its own form only.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Actions\AddOwnerChoice;
use Stats4sd\OdkLink\Core\Actions\DeleteOwnerChoice;
use Stats4sd\OdkLink\Core\Actions\HideChoice;
use Stats4sd\OdkLink\Core\Actions\UnhideChoice;
use Stats4sd\OdkLink\Core\Actions\UpdateOwnerChoice;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\HiddenChoice;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

function addOwnerChoice(Form $form, ChoiceList $list, string $name, array $labels = [], string $filterKey = '', array $extra = [], ?Actor $by = null): Choice
{
    return app(AddOwnerChoice::class)->handle($by ?? asSystem(), $form, $list, $name, $labels, $filterKey, $extra);
}

function updateOwnerChoice(Form $form, Choice $choice, string $name, ?string $filterKey = null, ?array $extra = null, ?Actor $by = null): Choice
{
    return app(UpdateOwnerChoice::class)->handle($by ?? asSystem(), $form, $choice, $name, $filterKey, $extra);
}

function deleteOwnerChoice(Form $form, Choice $choice, ?Actor $by = null): void
{
    app(DeleteOwnerChoice::class)->handle($by ?? asSystem(), $form, $choice);
}

function hideChoice(Form $form, Choice $choice, ?Actor $by = null): void
{
    app(HideChoice::class)->handle($by ?? asSystem(), $form, $choice);
}

function unhideChoice(Form $form, Choice $choice, ?Actor $by = null): void
{
    app(UnhideChoice::class)->handle($by ?? asSystem(), $form, $choice);
}

/**
 * A list of the template with these template choices in this order, each labelled in English, and a
 * question that uses it in the template's first module, so every form of the template has the list.
 *
 * @param  list<string>  $choices  `name`, or `name|filter` under a cascade filter.
 * @param  array<string, mixed>  $attributes  For the list.
 */
function templateListWithChoices(Template $template, string $listName, array $choices, array $attributes = []): ChoiceList
{
    $list = ChoiceList::factory()->create(['template_id' => $template->id, 'list_name' => $listName, ...$attributes]);
    $english = Language::query()->firstOrCreate(['tag' => 'en'], ['name' => 'English']);

    foreach ($choices as $index => $named) {
        [$name, $filterKey] = [...explode('|', $named), ''];
        $choice = Choice::factory()->create(['choice_list_id' => $list->id, 'name' => $name, 'filter_key' => $filterKey, 'position' => $index + 1]);
        Text::factory()->forItem($choice)->create(['language_id' => $english->id, 'text' => ucfirst($name)]);
    }

    $module = baseModule($template, 'household');
    $variant = ModuleVariant::query()->where('module_id', $module->id)->whereNull('owner_id')->first()
        ?? ModuleVariant::factory()->create(['module_id' => $module->id]);
    SurveyRow::factory()->select($list)->create(['module_variant_id' => $variant->id, 'name' => "which_{$listName}"]);

    return $list;
}

/** Expects the refusal, and that it wrote and marked nothing. */
function expectOwnerChoiceRefused(Closure $call, string $reason): void
{
    $before = ownerRows();

    try {
        $call();
        $refusal = null;
    } catch (OwnerContentRefused $refused) {
        $refusal = $refused->reason();
    }

    expect($refusal)->toBe($reason)
        ->and(ownerRows())->toBe($before);
}

beforeEach(function () {
    $this->template = templateWithModules(['household']);
    $this->list = templateListWithChoices($this->template, 'crops', ['maize', 'beans', 'rice'], ['owners_may_add' => true, 'owners_may_hide' => true]);
    $this->team = Team::factory()->create();
    $this->otherTeam = Team::factory()->create();
    $this->form = formOf($this->template, $this->team);
    $this->otherForm = formOf($this->template, $this->otherTeam);
});

describe('every owner choice action', function () {
    it('is guarded as a change to the owner\'s choices', function (string $action) {
        $beans = baseChoice($this->template, 'crops', 'beans');
        $own = addOwnerChoice($this->form, $this->list, 'sorghum');
        hideChoice($this->form, baseChoice($this->template, 'crops', 'rice'));

        $call = match ($action) {
            'add' => fn (Actor $by) => addOwnerChoice($this->form, $this->list, 'millet', by: $by),
            'update' => fn (Actor $by) => updateOwnerChoice($this->form, $own, 'cassava', by: $by),
            'delete' => fn (Actor $by) => deleteOwnerChoice($this->form, $own, $by),
            'hide' => fn (Actor $by) => hideChoice($this->form, $beans, $by),
            'unhide' => fn (Actor $by) => unhideChoice($this->form, baseChoice($this->template, 'crops', 'rice'), $by),
        };

        expectGuarded($call, Ability::OwnerChoicesManage, $this->form);

        expect(resolvedChoices($this->form, 'crops'))->toBe(match ($action) {
            'add' => ['maize', 'beans', 'sorghum', 'millet'],
            'update' => ['maize', 'beans', 'cassava'],
            'delete' => ['maize', 'beans'],
            'hide' => ['maize', 'sorghum'],
            'unhide' => ['maize', 'beans', 'rice', 'sorghum'],
        });
    })->with(['add', 'update', 'delete', 'hide', 'unhide']);

    it('refuses a target that is not this owner\'s under this template', function (string $action, string $whose) {
        $elsewhere = templateWithModules(['household']);
        $theirList = $whose === 'another template'
            ? templateListWithChoices($elsewhere, 'crops', ['maize'], ['owners_may_add' => true, 'owners_may_hide' => true])
            : ChoiceList::factory()->ownedBy($this->otherTeam)->create(['template_id' => $this->template->id]);
        $theirOwnChoice = $whose === 'another template'
            ? addOwnerChoice(formOf($elsewhere, $this->team), $theirList, 'sorghum')
            : addOwnerChoice($this->otherForm, $this->list, 'sorghum');
        $notTheirTemplateChoice = $whose === 'another template'
            ? baseChoice($elsewhere, 'crops', 'maize')
            : Choice::factory()->create(['choice_list_id' => $theirList->id]);
        clearStale($this->form, $this->otherForm);
        $before = ownerRows();

        $call = match ($action) {
            'add' => fn () => addOwnerChoice($this->form, $theirList, 'millet'),
            'update' => fn () => updateOwnerChoice($this->form, $theirOwnChoice, 'millet'),
            'delete' => fn () => deleteOwnerChoice($this->form, $theirOwnChoice),
            'hide' => fn () => hideChoice($this->form, $notTheirTemplateChoice),
            'unhide' => fn () => unhideChoice($this->form, $notTheirTemplateChoice),
        };

        expect($call)->toThrow(OwnerMismatch::class)
            ->and(ownerRows())->toBe($before);
    })->with(['add', 'update', 'delete', 'hide', 'unhide'])->with(['another template', 'another owner']);
});

describe('AddOwnerChoice', function () {
    it('puts the choice after the template\'s and after the owner\'s earlier ones, in this owner\'s form only', function () {
        $sorghum = addOwnerChoice($this->form, $this->list, 'sorghum');
        addOwnerChoice($this->otherForm, $this->list, 'cassava');
        addOwnerChoice($this->form, $this->list, 'millet');

        expect($sorghum->only(['choice_list_id', 'owner_id', 'name', 'filter_key']))->toBe(['choice_list_id' => $this->list->id, 'owner_id' => $this->team->id, 'name' => 'sorghum', 'filter_key' => ''])
            ->and(resolvedChoices($this->form, 'crops'))->toBe(['maize', 'beans', 'rice', 'sorghum', 'millet'])
            ->and(resolvedChoices($this->otherForm, 'crops'))->toBe(['maize', 'beans', 'rice', 'cassava']);
    });

    it('stores the labels as the owner\'s text and the other columns as a template choice stores them', function () {
        $choice = addOwnerChoice($this->form, $this->list, 'sorghum', ['en' => 'Sorghum'], extra: ['season' => 'dry', 'blank' => '']);

        $texts = Text::query()->where('item_type', MorphAliases::aliasFor(Choice::class))->where('item_id', $choice->id)->get();
        $resolved = collect(resolveForm($this->form)->list('crops')->choices)->firstWhere('name', 'sorghum');

        expect($texts)->toHaveCount(1)
            ->and($texts[0]->only(['owner_id', 'text', 'language_id']))->toBe(['owner_id' => $this->team->id, 'text' => 'Sorghum', 'language_id' => languageId('en')])
            ->and($texts[0]->field)->toBe(TextField::Label)
            ->and($resolved->text(TextField::Label, 'en')?->text)->toBe('Sorghum')
            ->and($choice->refresh()->extra)->toEqual([['header' => 'season', 'value' => 'dry']]);
    });

    it('marks this owner\'s form, and no other form of the template', function () {
        addOwnerChoice($this->form, $this->list, 'sorghum');

        expect(staleReasons($this->form, $this->otherForm))->toBe([$this->form->id => MarkFormsStale::OWNER_CHOICES, $this->otherForm->id => null]);
    });

    it('refuses a list the administrator does not let owners add to', function () {
        $this->list->update(['owners_may_add' => false]);

        expectOwnerChoiceRefused(fn () => addOwnerChoice($this->form, $this->list, 'sorghum'), OwnerContentRefused::ADDING_NOT_ALLOWED);
    });

    it('adds to the owner\'s own list without that permission', function () {
        $own = ChoiceList::factory()->ownedBy($this->team)->create(['template_id' => $this->template->id]);

        $choice = addOwnerChoice($this->form, $own, 'sorghum');

        expect($choice->exists)->toBeTrue()
            ->and($choice->only(['choice_list_id', 'owner_id']))->toBe(['choice_list_id' => $own->id, 'owner_id' => $this->team->id])
            ->and(staleReasons($this->form, $this->otherForm))->toBe([$this->form->id => MarkFormsStale::OWNER_CHOICES, $this->otherForm->id => null]);
    });

    it('refuses a name ODK cannot use as a choice value', function (string $name) {
        expectOwnerChoiceRefused(fn () => addOwnerChoice($this->form, $this->list, $name), OwnerContentRefused::CHOICE_NAME_INVALID);
    })->with([
        'empty' => [''],
        'white space' => ['has space'],
        '256 characters' => [str_repeat('a', 256)],
    ]);

    it('accepts a name of 255 characters', function () {
        expect(addOwnerChoice($this->form, $this->list, str_repeat('a', 255))->exists)->toBeTrue();
    });

    it('refuses a name the owner already added to the list', function () {
        addOwnerChoice($this->form, $this->list, 'sorghum');
        clearStale($this->form);

        expectOwnerChoiceRefused(fn () => addOwnerChoice($this->form, $this->list, 'sorghum'), OwnerContentRefused::CHOICE_NAME_TAKEN);
    });

    it('refuses the name of a live template choice under the same filter', function () {
        expectOwnerChoiceRefused(fn () => addOwnerChoice($this->form, $this->list, 'maize'), OwnerContentRefused::CHOICE_NAME_TAKEN);
    });

    it('refuses the name of a template choice the owner hides', function () {
        hideChoice($this->form, baseChoice($this->template, 'crops', 'maize'));
        clearStale($this->form);

        expectOwnerChoiceRefused(fn () => addOwnerChoice($this->form, $this->list, 'maize'), OwnerContentRefused::CHOICE_NAME_TAKEN);
    });

    it('accepts a name another owner added', function () {
        addOwnerChoice($this->otherForm, $this->list, 'sorghum');

        addOwnerChoice($this->form, $this->list, 'sorghum');

        expect(resolvedChoices($this->form, 'crops'))->toBe(['maize', 'beans', 'rice', 'sorghum']);
    });

    it('accepts the name of a template choice under another filter', function () {
        addOwnerChoice($this->form, $this->list, 'maize', filterKey: 'north');

        expect(resolvedChoices($this->form, 'crops'))->toBe(['maize', 'beans', 'rice', 'maize|north']);
    });

    it('accepts the name of a template choice that has left the template', function () {
        baseChoice($this->template, 'crops', 'rice')->forceFill(['retired_at' => now()])->save();

        addOwnerChoice($this->form, $this->list, 'rice');

        expect(resolvedChoices($this->form, 'crops'))->toBe(['maize', 'beans', 'rice'])
            ->and(resolvedChoices($this->otherForm, 'crops'))->toBe(['maize', 'beans']);
    });

    it('refuses a list that has left the template', function () {
        $this->list->forceFill(['retired_at' => now()])->save();

        expectOwnerChoiceRefused(fn () => addOwnerChoice($this->form, $this->list, 'sorghum'), OwnerContentRefused::LIST_RETIRED);
    });

    it('rejects a label in a language that is not installed, and writes nothing', function () {
        $before = ownerRows();

        expect(fn () => addOwnerChoice($this->form, $this->list, 'sorghum', ['en' => 'Sorghum', 'x-none' => 'Sorgho']))->toThrow(InvalidArgumentException::class)
            ->and(ownerRows())->toBe($before);
    });
});

describe('UpdateOwnerChoice', function () {
    beforeEach(function () {
        $this->sorghum = addOwnerChoice($this->form, $this->list, 'sorghum', ['en' => 'Sorghum']);
        clearStale($this->form);
    });

    it('changes the name, the filter and the other columns', function () {
        $returned = updateOwnerChoice($this->form, $this->sorghum, 'millet', 'north', ['season' => 'dry']);

        expect($returned->is($this->sorghum))->toBeTrue()
            ->and($this->sorghum->refresh()->only(['name', 'filter_key', 'extra']))->toEqual(['name' => 'millet', 'filter_key' => 'north', 'extra' => [['header' => 'season', 'value' => 'dry']]])
            ->and(resolvedChoices($this->form, 'crops'))->toBe(['maize', 'beans', 'rice', 'millet|north'])
            ->and(staleReasons($this->form, $this->otherForm))->toBe([$this->form->id => MarkFormsStale::OWNER_CHOICES, $this->otherForm->id => null]);
    });

    it('succeeds when the name is kept', function () {
        updateOwnerChoice($this->form, $this->sorghum, 'sorghum', extra: ['season' => 'dry']);

        expect($this->sorghum->refresh()->only(['name', 'extra']))->toEqual(['name' => 'sorghum', 'extra' => [['header' => 'season', 'value' => 'dry']]])
            ->and(staleReasons($this->form, $this->otherForm))->toBe([$this->form->id => MarkFormsStale::OWNER_CHOICES, $this->otherForm->id => null]);
    });

    it('writes nothing and marks nothing when nothing changes', function (?string $filterKey, ?array $extra) {
        updateOwnerChoice($this->form, $this->sorghum, 'sorghum', 'north', ['season' => 'dry']);
        clearStale($this->form);
        $this->travel(1)->hours();
        $before = ownerRows();

        updateOwnerChoice($this->form, $this->sorghum, 'sorghum', $filterKey, $extra);

        expect(ownerRows())->toBe($before);
    })->with([
        'the same values' => ['north', ['season' => 'dry']],
        'filter and columns not given' => [null, null],
    ]);

    it('refuses a new name that is taken', function (string $name) {
        addOwnerChoice($this->form, $this->list, 'millet');
        clearStale($this->form);

        expectOwnerChoiceRefused(fn () => updateOwnerChoice($this->form, $this->sorghum, $name), OwnerContentRefused::CHOICE_NAME_TAKEN);
    })->with([
        'by a template choice' => ['maize'],
        'by another of the owner\'s choices' => ['millet'],
    ]);

    it('refuses a name ODK cannot use as a choice value', function () {
        expectOwnerChoiceRefused(fn () => updateOwnerChoice($this->form, $this->sorghum, 'has space'), OwnerContentRefused::CHOICE_NAME_INVALID);
    });

    it('refuses a choice of the template', function () {
        expectOwnerChoiceRefused(fn () => updateOwnerChoice($this->form, baseChoice($this->template, 'crops', 'maize'), 'corn'), OwnerContentRefused::NOT_OWNER_CHOICE);

        expect(baseChoice($this->template, 'crops', 'maize')->exists)->toBeTrue();
    });

    it('stays allowed after the administrator stops owners adding to the list', function () {
        $this->list->update(['owners_may_add' => false]);

        updateOwnerChoice($this->form, $this->sorghum, 'millet');

        expect(resolvedChoices($this->form, 'crops'))->toBe(['maize', 'beans', 'rice', 'millet']);
    });
});

describe('DeleteOwnerChoice', function () {
    it('removes the choice and its texts, and marks this owner\'s form', function () {
        $sorghum = addOwnerChoice($this->form, $this->list, 'sorghum', ['en' => 'Sorghum']);
        $theirs = addOwnerChoice($this->otherForm, $this->list, 'sorghum', ['en' => 'Their sorghum']);
        clearStale($this->form, $this->otherForm);

        deleteOwnerChoice($this->form, $sorghum);

        $textsOf = fn (Choice $choice): int => Text::query()->where('item_type', MorphAliases::aliasFor(Choice::class))->where('item_id', $choice->id)->count();

        expect(Choice::query()->whereKey($sorghum->id)->exists())->toBeFalse()
            ->and($textsOf($sorghum))->toBe(0)
            ->and($textsOf($theirs))->toBe(1)
            ->and(resolvedChoices($this->form, 'crops'))->toBe(['maize', 'beans', 'rice'])
            ->and(resolvedChoices($this->otherForm, 'crops'))->toBe(['maize', 'beans', 'rice', 'sorghum'])
            ->and(staleReasons($this->form, $this->otherForm))->toBe([$this->form->id => MarkFormsStale::OWNER_CHOICES, $this->otherForm->id => null]);
    });

    it('refuses a choice of the template', function () {
        $maize = baseChoice($this->template, 'crops', 'maize');

        expectOwnerChoiceRefused(fn () => deleteOwnerChoice($this->form, $maize), OwnerContentRefused::NOT_OWNER_CHOICE);

        expect(Choice::query()->whereKey($maize->id)->exists())->toBeTrue()
            ->and(Text::query()->where('item_type', MorphAliases::aliasFor(Choice::class))->where('item_id', $maize->id)->count())->toBe(1);
    });
});

describe('HideChoice', function () {
    it('leaves the choice out of this owner\'s form only, and marks that form only', function () {
        hideChoice($this->form, baseChoice($this->template, 'crops', 'beans'));

        expect(resolvedChoices($this->form, 'crops'))->toBe(['maize', 'rice'])
            ->and(resolvedChoices($this->otherForm, 'crops'))->toBe(['maize', 'beans', 'rice'])
            ->and(staleReasons($this->form, $this->otherForm))->toBe([$this->form->id => MarkFormsStale::HIDDEN_CHOICES, $this->otherForm->id => null]);
    });

    it('hides one of two choices of one name under different filters, and keeps the other', function () {
        templateListWithChoices($this->template, 'district', ['central|north', 'central|south', 'coast|south'], ['owners_may_hide' => true]);

        hideChoice($this->form, baseChoice($this->template, 'district', 'central', 'north'));

        expect(resolvedChoices($this->form, 'district'))->toBe(['central|south', 'coast|south']);
    });

    it('keeps a choice of the same name in another list', function () {
        templateListWithChoices($this->template, 'staple', ['maize', 'wheat'], ['owners_may_hide' => true]);

        hideChoice($this->form, baseChoice($this->template, 'crops', 'maize'));

        expect(resolvedChoices($this->form, 'crops'))->toBe(['beans', 'rice'])
            ->and(resolvedChoices($this->form, 'staple'))->toBe(['maize', 'wheat']);
    });

    it('refuses a list the administrator does not let owners hide in', function () {
        $this->list->update(['owners_may_hide' => false]);

        expectOwnerChoiceRefused(fn () => hideChoice($this->form, baseChoice($this->template, 'crops', 'beans')), OwnerContentRefused::HIDING_NOT_ALLOWED);
    });

    it('refuses a choice that is not a live choice of the template', function (string $which) {
        $choice = match ($which) {
            'the owner\'s own' => addOwnerChoice($this->form, $this->list, 'sorghum'),
            'of the owner\'s own list' => Choice::factory()->create(['choice_list_id' => ChoiceList::factory()->ownedBy($this->team)->ownersMayHide()->create(['template_id' => $this->template->id])->id]),
            'retired' => tap(baseChoice($this->template, 'crops', 'rice'), fn (Choice $rice) => $rice->forceFill(['retired_at' => now()])->save()),
        };
        clearStale($this->form);

        expectOwnerChoiceRefused(fn () => hideChoice($this->form, $choice), OwnerContentRefused::NOT_TEMPLATE_CHOICE);
    })->with(['the owner\'s own', 'of the owner\'s own list', 'retired']);

    it('writes one row for a choice hidden twice, and the second marks nothing', function () {
        $beans = baseChoice($this->template, 'crops', 'beans');
        hideChoice($this->form, $beans);
        clearStale($this->form);
        $this->travel(1)->hours();
        $before = ownerRows();

        hideChoice($this->form, $beans);

        expect(ownerRows())->toBe($before)
            ->and(HiddenChoice::query()->where('owner_id', $this->team->id)->where('choice_id', $beans->id)->count())->toBe(1);
    });

    it('lets each owner hide the same choice', function () {
        $beans = baseChoice($this->template, 'crops', 'beans');

        hideChoice($this->form, $beans);
        hideChoice($this->otherForm, $beans);

        expect(DB::table('odk_hidden_choices')->where('choice_id', $beans->id)->orderBy('owner_id')->pluck('owner_id')->all())->toBe([$this->team->id, $this->otherTeam->id]);
    });
});

describe('UnhideChoice', function () {
    beforeEach(function () {
        $this->beans = baseChoice($this->template, 'crops', 'beans');
        hideChoice($this->form, $this->beans);
        hideChoice($this->otherForm, $this->beans);
        clearStale($this->form, $this->otherForm);
    });

    it('puts the choice back at its place in the template, in this owner\'s form only', function () {
        unhideChoice($this->form, $this->beans);

        expect(resolvedChoices($this->form, 'crops'))->toBe(['maize', 'beans', 'rice'])
            ->and(resolvedChoices($this->otherForm, 'crops'))->toBe(['maize', 'rice'])
            ->and(staleReasons($this->form, $this->otherForm))->toBe([$this->form->id => MarkFormsStale::HIDDEN_CHOICES, $this->otherForm->id => null]);
    });

    it('stays allowed after the administrator stops owners hiding in the list', function () {
        $this->list->update(['owners_may_hide' => false]);

        unhideChoice($this->form, $this->beans);

        expect(resolvedChoices($this->form, 'crops'))->toBe(['maize', 'beans', 'rice']);
    });

    it('stays allowed for a choice that has left the template', function () {
        $this->beans->forceFill(['retired_at' => now()])->save();

        unhideChoice($this->form, $this->beans);

        expect(HiddenChoice::query()->where('owner_id', $this->team->id)->count())->toBe(0)
            ->and(HiddenChoice::query()->where('owner_id', $this->otherTeam->id)->count())->toBe(1);
    });

    it('writes nothing and marks nothing for a choice that is not hidden', function () {
        $this->travel(1)->hours();
        $before = ownerRows();

        unhideChoice($this->form, baseChoice($this->template, 'crops', 'maize'));

        expect(ownerRows())->toBe($before);
    });
});
