<?php

/*
 * C4 design, section 7 (L66, L78): an owner makes choice lists of its own for the questions of its own
 * content, and removes them once no question uses them.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Actions\AddOwnerChoice;
use Stats4sd\OdkLink\Core\Actions\AddOwnerQuestion;
use Stats4sd\OdkLink\Core\Actions\CreateOwnerChoiceList;
use Stats4sd\OdkLink\Core\Actions\CreateOwnerModule;
use Stats4sd\OdkLink\Core\Actions\DeleteOwnerChoiceList;
use Stats4sd\OdkLink\Core\Actions\DeleteOwnerQuestion;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Forms\ModuleRow;
use Stats4sd\OdkLink\Core\Models\Choice;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

function createOwnList(Form $form, string $listName, ?Actor $by = null): ChoiceList
{
    return app(CreateOwnerChoiceList::class)->handle($by ?? asSystem(), $form, $listName);
}

function deleteOwnList(Form $form, ChoiceList $list, ?Actor $by = null): void
{
    app(DeleteOwnerChoiceList::class)->handle($by ?? asSystem(), $form, $list);
}

/** A choice of the owner's in the list, labelled in English and French. */
function ownListChoice(Form $form, ChoiceList $list, string $name): Choice
{
    return app(AddOwnerChoice::class)->handle(asSystem(), $form, $list, $name, ['en' => ucfirst($name), 'fr' => "{$name} (fr)"]);
}

/** A question of the owner's own module `extra` that uses the list. The module is made on first use. */
function ownListQuestion(Form $form, ChoiceList $list, string $name): SurveyRow
{
    $module = DB::table('odk_modules')->where('template_id', $form->template_id)->where('owner_id', $form->owner_id)->where('key', 'extra')->value('id')
        ?? app(CreateOwnerModule::class)->handle(asSystem(), $form, 'extra', 'Extra')->id;

    return app(AddOwnerQuestion::class)->handle(asSystem(), $form, ModuleVariant::query()->where('module_id', $module)->sole(), new ModuleRow($name, "select_one {$list->list_name}"));
}

/** @return list<string> The labels stored for the choices of a list, sorted. */
function ownListLabels(int ...$choiceIds): array
{
    return Text::query()->where('item_type', MorphAliases::aliasFor(Choice::class))->whereIn('item_id', $choiceIds)->orderBy('text')->pluck('text')->all();
}

/** Expects the refusal, and that it wrote and marked nothing. */
function expectOwnListRefused(Closure $call, string $reason): void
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
    prepareImports();

    $this->template = importedTemplate();
    $this->team = Team::factory()->create();
    $this->otherTeam = Team::factory()->create();
    $this->form = formOf($this->template, $this->team);
    $this->otherForm = formOf($this->template, $this->otherTeam);
});

describe('CreateOwnerChoiceList', function () {
    it('is guarded as a change to the form', function () {
        expectGuarded(fn (Actor $by) => createOwnList($this->form, 'colours', $by), Ability::FormsManage, $this->form);

        expect(ChoiceList::query()->where('owner_id', $this->team->id)->pluck('list_name')->all())->toBe(['colours']);
    });

    it('makes a list of the owner\'s under the template, which only the owner adds to', function () {
        $list = createOwnList($this->form, 'colours');

        expect($list->refresh()->only(['template_id', 'owner_id', 'list_name', 'owners_may_add', 'owners_may_hide', 'retired_at']))->toBe([
            'template_id' => $this->template->id,
            'owner_id' => $this->team->id,
            'list_name' => 'colours',
            'owners_may_add' => true,
            'owners_may_hide' => false,
            'retired_at' => null,
        ])
            ->and(Choice::query()->where('choice_list_id', $list->id)->count())->toBe(0);
    });

    it('marks no form: a list no question uses changes nothing a form is built from', function () {
        createOwnList($this->form, 'colours');

        expect(staleReasons($this->form, $this->otherForm))->toBe([$this->form->id => null, $this->otherForm->id => null]);
    });

    it('refuses a name ODK cannot use for a list', function (string $listName) {
        expectOwnListRefused(fn () => createOwnList($this->form, $listName), OwnerContentRefused::LIST_NAME_INVALID);
    })->with([
        'empty' => [''],
        'starting with a digit' => ['1colours'],
        'white space' => ['two words'],
        'a trailing line break' => ["colours\n"],
        '101 characters' => [str_repeat('a', 101)],
    ]);

    it('accepts a name of 100 characters', function () {
        expect(createOwnList($this->form, str_repeat('a', 100))->exists)->toBeTrue();
    });

    it('refuses the name of a live list of the template', function () {
        expectOwnListRefused(fn () => createOwnList($this->form, 'crop_list'), OwnerContentRefused::LIST_NAME_TAKEN);
    });

    it('refuses a name the owner already used', function () {
        createOwnList($this->form, 'colours');

        expectOwnListRefused(fn () => createOwnList($this->form, 'colours'), OwnerContentRefused::LIST_NAME_TAKEN);
    });

    it('accepts a name another owner used, and keeps the two lists apart', function () {
        $theirs = createOwnList($this->otherForm, 'colours');
        ownListChoice($this->otherForm, $theirs, 'red');

        $ours = createOwnList($this->form, 'colours');
        ownListChoice($this->form, $ours, 'blue');
        ownListQuestion($this->form, $ours, 'favourite');

        expect($ours->id)->not->toBe($theirs->id)
            ->and(resolvedChoices($this->form, 'colours'))->toBe(['blue']);
    });

    it('accepts the name of a list that has left the template', function () {
        DB::table('odk_choice_lists')->where('id', baseList($this->template, 'crop_use')->id)->update(['retired_at' => now()]);

        expect(createOwnList($this->form, 'crop_use')->owner_id)->toBe($this->team->id);
    });
});

describe('DeleteOwnerChoiceList', function () {
    it('is guarded as a change to the form', function () {
        $list = createOwnList($this->form, 'colours');

        expectGuarded(fn (Actor $by) => deleteOwnList($this->form, $list, $by), Ability::FormsManage, $this->form);

        expect(ChoiceList::query()->whereKey($list->id)->exists())->toBeFalse();
    });

    it('removes the list with its choices and their labels, and leaves another owner\'s list of the same name', function () {
        $list = createOwnList($this->form, 'colours');
        $red = ownListChoice($this->form, $list, 'red');
        $blue = ownListChoice($this->form, $list, 'blue');
        $theirs = createOwnList($this->otherForm, 'colours');
        $theirRed = ownListChoice($this->otherForm, $theirs, 'red');
        clearStale($this->form, $this->otherForm);

        deleteOwnList($this->form, $list);

        expect(ChoiceList::query()->whereKey($list->id)->exists())->toBeFalse()
            ->and(Choice::query()->where('choice_list_id', $list->id)->count())->toBe(0)
            ->and(ownListLabels($red->id, $blue->id))->toBe([])
            ->and(ChoiceList::query()->whereKey($theirs->id)->exists())->toBeTrue()
            ->and(ownListLabels($theirRed->id))->toBe(['Red', 'red (fr)'])
            ->and(staleReasons($this->form, $this->otherForm))->toBe([$this->form->id => null, $this->otherForm->id => null]);
    });

    it('refuses a list a question uses, until the question is gone', function () {
        $list = createOwnList($this->form, 'colours');
        ownListChoice($this->form, $list, 'red');
        $question = ownListQuestion($this->form, $list, 'favourite');
        clearStale($this->form);

        expectOwnListRefused(fn () => deleteOwnList($this->form, $list), OwnerContentRefused::LIST_IN_USE);

        app(DeleteOwnerQuestion::class)->handle(asSystem(), $this->form, $question);
        deleteOwnList($this->form, $list);

        expect(ChoiceList::query()->whereKey($list->id)->exists())->toBeFalse();
    });

    it('refuses a list of the template', function () {
        $list = baseList($this->template, 'crop_use');
        DB::table('odk_survey_rows')->where('choice_list_id', $list->id)->delete();

        expectOwnListRefused(fn () => deleteOwnList($this->form, $list), OwnerContentRefused::NOT_OWNER_LIST);

        expect(ChoiceList::query()->whereKey($list->id)->exists())->toBeTrue()
            ->and(Choice::query()->where('choice_list_id', $list->id)->count())->toBeGreaterThan(0);
    });

    it('refuses a list of another owner or of another template', function (string $whose) {
        $theirs = $whose === 'another owner'
            ? createOwnList($this->otherForm, 'colours')
            : createOwnList(formOf(templateWithModules(['household']), $this->team), 'colours');
        $before = ownerRows();

        expect(fn () => deleteOwnList($this->form, $theirs))->toThrow(OwnerMismatch::class)
            ->and(ownerRows())->toBe($before);
    })->with(['another owner', 'another template']);
});
