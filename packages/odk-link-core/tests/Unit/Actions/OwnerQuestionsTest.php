<?php

/*
 * C4 design, section 7 (L25, L66, L78): the owner's users change the questions of content they maintain,
 * an own module or a replacement started as a copy, one question at a time. Content the host maintains and
 * the template's own content are refused, and so is a row that opens or closes a group or repeat.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Actions\AddOwnerQuestion;
use Stats4sd\OdkLink\Core\Actions\CopyModuleForOwner;
use Stats4sd\OdkLink\Core\Actions\CreateOwnerChoiceList;
use Stats4sd\OdkLink\Core\Actions\CreateOwnerModule;
use Stats4sd\OdkLink\Core\Actions\DeleteOwnerQuestion;
use Stats4sd\OdkLink\Core\Actions\ReplaceModule;
use Stats4sd\OdkLink\Core\Actions\UpdateOwnerQuestion;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\ManagedBy;
use Stats4sd\OdkLink\Core\Enums\TextField;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Forms\ModuleContent;
use Stats4sd\OdkLink\Core\Forms\ModuleContentStore;
use Stats4sd\OdkLink\Core\Forms\ModuleRow;
use Stats4sd\OdkLink\Core\Forms\ProblemCode;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

/** The rows of the template's `crops` module in `template-v1.xlsx`, as stored, in order. */
const OWN_QUESTION_CROPS_ROWS = ['crop_rep', 'crop', 'area', 'crop_uses', 'plot_rep', 'plot_name', 'plot_trees', '__end:plot_rep', '__end:crop_rep'];

function ownQuestion(string $name, string $type = 'text', array $texts = [], array $columns = [], array $extra = []): ModuleRow
{
    return new ModuleRow($name, $type, $columns, $extra, $texts);
}

function addOwnQuestion(Form $form, ModuleVariant $variant, ModuleRow $question, ?string $after = null, ?Actor $by = null): SurveyRow
{
    return app(AddOwnerQuestion::class)->handle($by ?? asSystem(), $form, $variant, $question, $after);
}

function updateOwnQuestion(Form $form, SurveyRow $row, ModuleRow $question, ?Actor $by = null): SurveyRow
{
    return app(UpdateOwnerQuestion::class)->handle($by ?? asSystem(), $form, $row, $question);
}

function deleteOwnQuestion(Form $form, SurveyRow $row, ?Actor $by = null): void
{
    app(DeleteOwnerQuestion::class)->handle($by ?? asSystem(), $form, $row);
}

/** The team's own module of that key, made by the action, and its content. */
function ownQuestionModule(Form $form, string $key, ManagedBy $managedBy = ManagedBy::Team): ModuleVariant
{
    $module = app(CreateOwnerModule::class)->handle(asSystem(), $form, $key, ucfirst($key), null, $managedBy);

    return ModuleVariant::query()->where('module_id', $module->id)->sole();
}

/** The team's replacement of a template module, started as a copy for its users to edit. */
function ownQuestionCopy(Form $form, Template $template, string $key): ModuleVariant
{
    return app(CopyModuleForOwner::class)->handle(asSystem(), $form, baseModule($template, $key));
}

/** The stored row of that name in the content. */
function ownQuestionRow(ModuleVariant $variant, string $name): SurveyRow
{
    return SurveyRow::query()->where('module_variant_id', $variant->id)->where('name', $name)->sole();
}

/** @return list<string> The names of the content's stored rows, in order. */
function ownQuestionNames(ModuleVariant $variant): array
{
    return SurveyRow::query()->where('module_variant_id', $variant->id)->orderBy('position')->orderBy('id')->pluck('name')->all();
}

/** @return array<string, string> The owner's text of a row, as `field.tag` => text. */
function ownQuestionTexts(SurveyRow $row): array
{
    return Text::query()
        ->where('item_type', MorphAliases::aliasFor(SurveyRow::class))
        ->where('item_id', $row->id)
        ->with('language')
        ->get()
        ->mapWithKeys(fn (Text $text): array => ["{$text->field->value}.{$text->language->tag}" => $text->text])
        ->sortKeys()
        ->all();
}

/** Expects the refusal, and that it wrote and marked nothing. */
function expectOwnQuestionRefused(Closure $call, string $reason): void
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
    DB::table('odk_modules')->where('template_id', $this->template->id)->update(['is_replaceable' => true]);

    $this->team = Team::factory()->create();
    $this->otherTeam = Team::factory()->create();
    $this->form = formOf($this->template, $this->team);
    $this->otherForm = formOf($this->template, $this->otherTeam);

    // The two kinds of content the owner's users edit row by row, and a question to act on in each.
    $this->own = ownQuestionModule($this->form, 'extra');
    addOwnQuestion($this->form, $this->own, ownQuestion('extra_one'));
    addOwnQuestion($this->form, $this->own, ownQuestion('extra_two'));
    $this->copy = ownQuestionCopy($this->form, $this->template, 'crops');

    $this->content = fn (string $which): ModuleVariant => $which === 'an own module' ? $this->own : $this->copy;
    $this->question = fn (string $which): SurveyRow => $which === 'an own module' ? ownQuestionRow($this->own, 'extra_one') : ownQuestionRow($this->copy, 'area');

    clearStale($this->form, $this->otherForm);
});

dataset('editable content', ['an own module', 'a copied replacement']);
dataset('question actions', ['add', 'update', 'delete']);

describe('every owner question action', function () {
    it('is guarded as a change to the form', function (string $action) {
        $one = ownQuestionRow($this->own, 'extra_one');

        $call = match ($action) {
            'add' => fn (Actor $by) => addOwnQuestion($this->form, $this->own, ownQuestion('extra_three'), by: $by),
            'update' => fn (Actor $by) => updateOwnQuestion($this->form, $one, ownQuestion('extra_first'), $by),
            'delete' => fn (Actor $by) => deleteOwnQuestion($this->form, $one, $by),
        };

        expectGuarded($call, Ability::FormsManage, $this->form);

        expect(ownQuestionNames($this->own))->toBe(match ($action) {
            'add' => ['extra_one', 'extra_two', 'extra_three'],
            'update' => ['extra_first', 'extra_two'],
            'delete' => ['extra_two'],
        });
    })->with('question actions');

    it('marks this owner\'s form as a change of its questions, and no other form', function (string $action, string $which) {
        match ($action) {
            'add' => addOwnQuestion($this->form, ($this->content)($which), ownQuestion('tenure')),
            'update' => updateOwnQuestion($this->form, ($this->question)($which), ownQuestion('tenure', 'integer')),
            'delete' => deleteOwnQuestion($this->form, ($this->question)($which)),
        };

        expect(staleReasons($this->form, $this->otherForm))->toBe([$this->form->id => MarkFormsStale::OWNER_QUESTIONS, $this->otherForm->id => null]);
    })->with('question actions')->with('editable content');

    it('recomputes the content hash from the rows it leaves', function (string $action, string $which) {
        $variant = ($this->content)($which);
        $before = $variant->refresh()->content_hash;

        match ($action) {
            'add' => addOwnQuestion($this->form, $variant, ownQuestion('tenure', texts: ['label' => ['en' => 'Tenure']])),
            'update' => updateOwnQuestion($this->form, ($this->question)($which), ownQuestion('tenure', 'integer', ['label' => ['en' => 'Tenure']])),
            'delete' => deleteOwnQuestion($this->form, ($this->question)($which)),
        };

        expect($variant->refresh()->content_hash)->toBe(app(ModuleContentStore::class)->read($variant)->hash())
            ->and($variant->content_hash)->not->toBe($before);
    })->with('question actions')->with('editable content');

    it('refuses the template\'s own content', function (string $action) {
        $templateContent = ModuleVariant::query()->where('module_id', baseModule($this->template, 'household')->id)->whereNull('owner_id')->sole();
        $size = baseRow($this->template, 'hh_size');

        expectOwnQuestionRefused(match ($action) {
            'add' => fn () => addOwnQuestion($this->form, $templateContent, ownQuestion('tenure')),
            'update' => fn () => updateOwnQuestion($this->form, $size, ownQuestion('hh_size', 'decimal')),
            'delete' => fn () => deleteOwnQuestion($this->form, $size),
        }, OwnerContentRefused::NOT_OWNER_QUESTION);

        expect(resolveForm($this->otherForm)->row('hh_size')->type)->toBe('integer')
            ->and(resolveForm($this->otherForm)->row('tenure'))->toBeNull();
    })->with('question actions');

    it('refuses content the host maintains', function (string $action, string $which) {
        $module = $which === 'a replacement'
            ? baseModule($this->template, 'livelihoods')
            : ownQuestionModule($this->form, 'hosted', ManagedBy::Host)->module;
        $hosted = app(ReplaceModule::class)->handle(asSystem(), $this->form, $module, new ModuleContent([ownQuestion('host_one'), ownQuestion('host_two')]));
        $one = ownQuestionRow($hosted, 'host_one');
        clearStale($this->form);

        expect($hosted->refresh()->managed_by)->toBe(ManagedBy::Host);

        expectOwnQuestionRefused(match ($action) {
            'add' => fn () => addOwnQuestion($this->form, $hosted, ownQuestion('tenure')),
            'update' => fn () => updateOwnQuestion($this->form, $one, ownQuestion('host_first')),
            'delete' => fn () => deleteOwnQuestion($this->form, $one),
        }, OwnerContentRefused::HOST_MANAGED);
    })->with('question actions')->with(['a replacement', 'an own module']);

    it('refuses content of another owner', function (string $action) {
        $theirs = ownQuestionModule($this->otherForm, 'theirs');
        $theirQuestion = addOwnQuestion($this->otherForm, $theirs, ownQuestion('their_one'));
        clearStale($this->otherForm);
        $before = ownerRows();

        $call = match ($action) {
            'add' => fn () => addOwnQuestion($this->form, $theirs, ownQuestion('tenure')),
            'update' => fn () => updateOwnQuestion($this->form, $theirQuestion, ownQuestion('tenure')),
            'delete' => fn () => deleteOwnQuestion($this->form, $theirQuestion),
        };

        expect($call)->toThrow(OwnerMismatch::class)
            ->and(ownerRows())->toBe($before);
    })->with('question actions');

    it('refuses to change or remove a row that opens or closes a group or repeat', function (string $action, string $name) {
        $row = ownQuestionRow($this->copy, $name);

        expectOwnQuestionRefused(match ($action) {
            'update' => fn () => updateOwnQuestion($this->form, $row, ownQuestion('crop_rep', 'begin repeat', ['label' => ['en' => 'Crops']])),
            'delete' => fn () => deleteOwnQuestion($this->form, $row),
        }, OwnerContentRefused::STRUCTURE_ROW);
    })->with(['update', 'delete'])->with(['crop_rep', '__end:crop_rep']);
});

describe('AddOwnerQuestion', function () {
    it('puts the question last, outside every group and repeat, when no place is given', function (string $which, array $expected) {
        $added = addOwnQuestion($this->form, ($this->content)($which), ownQuestion('tenure', 'integer', columns: ['required' => 'yes', 'relevant' => '${hh_size} > 0'], extra: ['bind::odk:length' => '3']));

        expect(ownQuestionNames(($this->content)($which)))->toBe($expected)
            ->and($added->refresh()->only(['name', 'type', 'path', 'position', 'required', 'relevant', 'constraint', 'choice_list_id']))->toBe([
                'name' => 'tenure', 'type' => 'integer', 'path' => '', 'position' => count($expected), 'required' => 'yes', 'relevant' => '${hh_size} > 0', 'constraint' => null, 'choice_list_id' => null,
            ])
            ->and($added->extra)->toEqual([['header' => 'bind::odk:length', 'value' => '3']])
            ->and(resolveForm($this->form)->row('tenure')?->moduleKey)->toBe($which === 'an own module' ? 'extra' : 'crops')
            ->and(resolveForm($this->otherForm)->row('tenure'))->toBeNull();
    })->with([
        'an own module' => ['an own module', ['extra_one', 'extra_two', 'tenure']],
        'a copied replacement' => ['a copied replacement', [...OWN_QUESTION_CROPS_ROWS, 'tenure']],
    ]);

    it('puts the question after the named row, inside the repeat that is open there', function (string $after, string $path, ?string $next) {
        $added = addOwnQuestion($this->form, $this->copy, ownQuestion('tenure'), $after);

        $names = ownQuestionNames($this->copy);
        $place = array_search('tenure', $names, true);

        expect($names[$place - 1])->toBe($after)
            ->and($names[$place + 1] ?? null)->toBe($next)
            ->and(array_values(array_diff($names, ['tenure'])))->toBe(OWN_QUESTION_CROPS_ROWS)
            ->and($added->refresh()->path)->toBe($path)
            ->and(SurveyRow::query()->where('module_variant_id', $this->copy->id)->orderBy('position')->pluck('position')->all())->toBe(range(1, 10))
            ->and(resolveForm($this->form)->row('tenure')->path)->toBe($path)
            ->and(ownQuestionRow($this->copy, 'plot_name')->path)->toBe('/crop_rep/plot_rep')
            ->and(ownQuestionRow($this->copy, '__end:crop_rep')->path)->toBe('');
    })->with([
        'the row that opens a repeat' => ['crop_rep', '/crop_rep', 'crop'],
        'a question in a repeat' => ['area', '/crop_rep', 'crop_uses'],
        'the last question of a nested repeat' => ['plot_trees', '/crop_rep/plot_rep', '__end:plot_rep'],
        'the end of a nested repeat' => ['__end:plot_rep', '/crop_rep', '__end:crop_rep'],
        'the end of the outer repeat' => ['__end:crop_rep', '', null],
    ]);

    it('puts the question inside the group that is open at its place', function () {
        $household = ownQuestionCopy($this->form, $this->template, 'household');

        $added = addOwnQuestion($this->form, $household, ownQuestion('tenure'), 'hh_size');

        $names = ownQuestionNames($household);

        expect(array_slice($names, 0, 5))->toBe(['hh_group', 'respondent_name', 'hh_size', 'tenure', 'n_children'])
            ->and($added->refresh()->path)->toBe('/hh_group')
            ->and(end($names))->toBe('__end:hh_group');
    });

    it('rejects a place that names no row of the content, and writes nothing', function (string $after) {
        $before = ownerRows();

        expect(fn () => addOwnQuestion($this->form, $this->copy, ownQuestion('tenure'), $after))->toThrow(InvalidArgumentException::class)
            ->and(ownerRows())->toBe($before);
    })->with([
        'no row at all' => ['nowhere'],
        'a row of another module of the form' => ['hh_size'],
        'a row of the owner\'s other content' => ['extra_one'],
    ]);

    it('stores the text given as the owner\'s, and the form shows it', function (string $which) {
        $added = addOwnQuestion($this->form, ($this->content)($which), ownQuestion('tenure', texts: [
            'label' => ['en' => 'Tenure', 'fr' => 'Régime foncier'],
            'hint' => ['en' => 'Own, rent or borrow'],
        ]));

        expect(ownQuestionTexts($added))->toBe(['hint.en' => 'Own, rent or borrow', 'label.en' => 'Tenure', 'label.fr' => 'Régime foncier'])
            ->and(Text::query()->where('item_type', MorphAliases::aliasFor(SurveyRow::class))->where('item_id', $added->id)->pluck('owner_id')->unique()->all())->toBe([$this->team->id])
            ->and(resolvedText($this->form, 'tenure', 'en'))->toBe('Tenure')
            ->and(resolvedText($this->form, 'tenure', 'fr'))->toBe('Régime foncier')
            ->and(resolvedText($this->form, 'tenure', 'fr-SN'))->toBeNull()
            ->and(resolvedText($this->form, 'tenure', 'en', TextField::Hint))->toBe('Own, rent or borrow');
    })->with('editable content');

    it('lets a select question use a list of the template or a list of the owner\'s own', function (string $whose) {
        $list = $whose === 'the template'
            ? baseList($this->template, 'crop_list')
            : app(CreateOwnerChoiceList::class)->handle(asSystem(), $this->form, 'tenure_kinds');

        $added = addOwnQuestion($this->form, $this->own, ownQuestion('tenure', "select_one {$list->list_name}"));

        expect($added->refresh()->choice_list_id)->toBe($list->id)
            ->and(resolveForm($this->form)->row('tenure')->listId)->toBe($list->id);
    })->with(['the template', 'the owner']);

    it('refuses a list that is neither the template\'s nor this owner\'s', function (string $whose) {
        if ($whose === 'another owner\'s') {
            app(CreateOwnerChoiceList::class)->handle(asSystem(), $this->otherForm, 'tenure_kinds');
        }

        expectOwnQuestionRefused(fn () => addOwnQuestion($this->form, $this->own, ownQuestion('tenure', 'select_one tenure_kinds')), OwnerContentRefused::LIST_UNKNOWN);
    })->with(['nobody\'s', 'another owner\'s']);

    it('refuses a row that opens or closes a group or repeat', function (string $type) {
        expectOwnQuestionRefused(fn () => addOwnQuestion($this->form, $this->own, ownQuestion('tenure_group', $type)), OwnerContentRefused::STRUCTURE_ROW);
    })->with(['begin group', 'begin_repeat', 'end group', 'end_repeat', 'Begin  Repeat']);

    it('refuses a name the form already has', function (string $which, string $name) {
        expectOwnQuestionRefused(fn () => addOwnQuestion($this->form, ($this->content)($which), ownQuestion($name)), OwnerContentRefused::QUESTION_NAME_TAKEN);
    })->with([
        'in the same own module' => ['an own module', 'extra_two'],
        'in the same replacement' => ['a copied replacement', 'crop'],
        'as a repeat of the same replacement' => ['a copied replacement', 'plot_rep'],
        'in a module of the template' => ['an own module', 'hh_size'],
        'in the owner\'s replacement of another module' => ['an own module', 'plot_name'],
        'in the owner\'s own module' => ['a copied replacement', 'extra_one'],
    ]);

    it('accepts a name the form does not have as it resolves now', function (string $where) {
        match ($where) {
            'only in another owner\'s content' => addOwnQuestion($this->otherForm, ownQuestionModule($this->otherForm, 'theirs'), ownQuestion('their_name')),
            'only in a module the form leaves out' => DB::table('odk_form_modules')->where('form_id', $this->form->id)->where('module_id', baseModule($this->template, 'livelihoods')->id)->update(['included' => false]),
            'only in template content the owner replaced' => deleteOwnQuestion($this->form, ownQuestionRow($this->copy, 'area')),
        };
        $name = match ($where) {
            'only in another owner\'s content' => 'their_name',
            'only in a module the form leaves out' => 'asset_name',
            'only in template content the owner replaced' => 'area',
        };

        addOwnQuestion($this->form, $this->own, ownQuestion($name));

        expect(ownQuestionNames($this->own))->toBe(['extra_one', 'extra_two', $name]);
    })->with([
        'only in another owner\'s content',
        'only in a module the form leaves out',
        'only in template content the owner replaced',
    ]);

    it('refuses a name ODK cannot use for a question', function (string $name) {
        expectOwnQuestionRefused(fn () => addOwnQuestion($this->form, $this->own, ownQuestion($name)), OwnerContentRefused::QUESTION_NAME_INVALID);
    })->with([
        'empty' => [''],
        'starting with a digit' => ['1st_question'],
        'white space' => ['has space'],
        'a colon, as a closing row is stored' => ['__end:tenure'],
        '256 characters' => [str_repeat('a', 256)],
    ]);

    it('refuses a question with any other fault', function (ModuleRow $question, string $reason) {
        expectOwnQuestionRefused(fn () => addOwnQuestion($this->form, $this->own, $question), $reason);
    })->with([
        'no type' => [fn () => ownQuestion('tenure', ''), OwnerContentRefused::QUESTION_TYPE_MISSING],
        'text in a language that is not installed' => [fn () => ownQuestion('tenure', texts: ['label' => ['x-none' => 'Tenure']]), OwnerContentRefused::LANGUAGE_UNKNOWN],
        'text for a field that does not exist' => [fn () => ownQuestion('tenure', texts: ['caption' => ['en' => 'Tenure']]), OwnerContentRefused::TEXT_FIELD_UNKNOWN],
    ]);
});

describe('UpdateOwnerQuestion', function () {
    it('changes the question as given and keeps the row and its place through a rename', function () {
        $area = ownQuestionRow($this->copy, 'area');

        $returned = updateOwnQuestion($this->form, $area, ownQuestion('area_ha', 'integer', ['label' => ['en' => 'Area'], 'hint' => ['fr' => 'En hectares']], ['required' => 'yes']));

        expect($returned->id)->toBe($area->id)
            ->and($returned->only(['name', 'type', 'path', 'position', 'required', 'constraint']))->toBe(['name' => 'area_ha', 'type' => 'integer', 'path' => '/crop_rep', 'position' => 3, 'required' => 'yes', 'constraint' => null])
            ->and(ownQuestionNames($this->copy))->toBe(['crop_rep', 'crop', 'area_ha', 'crop_uses', 'plot_rep', 'plot_name', 'plot_trees', '__end:plot_rep', '__end:crop_rep'])
            ->and(ownQuestionTexts($returned))->toBe(['hint.fr' => 'En hectares', 'label.en' => 'Area'])
            ->and(resolvedText($this->form, 'area_ha', 'en'))->toBe('Area')
            ->and(resolveForm($this->form)->row('area'))->toBeNull()
            ->and(resolveForm($this->otherForm)->row('area')->type)->toBe('decimal');
    });

    it('changes the type and list of a question that keeps its name', function () {
        $one = ownQuestionRow($this->own, 'extra_one');

        updateOwnQuestion($this->form, $one, ownQuestion('extra_one', 'select_one crop_list'));

        expect($one->refresh()->only(['name', 'type', 'position', 'choice_list_id']))->toBe(['name' => 'extra_one', 'type' => 'select_one crop_list', 'position' => 1, 'choice_list_id' => baseList($this->template, 'crop_list')->id]);
    });

    it('writes nothing and marks nothing for the question as it already is', function (string $which) {
        $row = ($this->question)($which);

        if ($which === 'an own module') {
            updateOwnQuestion($this->form, $row, ownQuestion('extra_one', 'integer', ['label' => ['en' => 'One', 'fr' => 'Un']], ['required' => 'yes', 'default' => '0'], ['bind::odk:length' => '3', 'another' => 'x']));
            clearStale($this->form);
        }

        $asStored = collect(app(ModuleContentStore::class)->read(($this->content)($which))->rows)->firstWhere('name', $row->name)['row'];
        $this->travel(1)->hours();
        $before = ownerRows();

        updateOwnQuestion($this->form, $row->refresh(), $asStored);

        expect(ownerRows())->toBe($before);
    })->with('editable content');

    it('refuses a new name the form already has', function (string $which, string $name) {
        expectOwnQuestionRefused(fn () => updateOwnQuestion($this->form, ($this->question)($which), ownQuestion($name)), OwnerContentRefused::QUESTION_NAME_TAKEN);
    })->with([
        'in the same own module' => ['an own module', 'extra_two'],
        'in the same replacement' => ['a copied replacement', 'crop'],
        'in a module of the template' => ['an own module', 'hh_size'],
        'in the owner\'s other content' => ['a copied replacement', 'extra_one'],
    ]);

    it('refuses a question with a fault', function (ModuleRow $question, string $reason) {
        expectOwnQuestionRefused(fn () => updateOwnQuestion($this->form, ownQuestionRow($this->own, 'extra_one'), $question), $reason);
    })->with([
        'a name ODK cannot use' => [fn () => ownQuestion('has space'), OwnerContentRefused::QUESTION_NAME_INVALID],
        'a list nobody has' => [fn () => ownQuestion('extra_one', 'select_one nowhere'), OwnerContentRefused::LIST_UNKNOWN],
        'a type that opens a repeat' => [fn () => ownQuestion('extra_one', 'begin repeat'), OwnerContentRefused::STRUCTURE_ROW],
    ]);
});

describe('DeleteOwnerQuestion', function () {
    it('removes the question with its text, and closes the gap it leaves', function () {
        $area = ownQuestionRow($this->copy, 'area');
        $textsBefore = ownQuestionTexts($area);

        deleteOwnQuestion($this->form, $area);

        expect($textsBefore)->not->toBe([])
            ->and(SurveyRow::query()->whereKey($area->id)->exists())->toBeFalse()
            ->and(ownQuestionTexts($area))->toBe([])
            ->and(ownQuestionNames($this->copy))->toBe(['crop_rep', 'crop', 'crop_uses', 'plot_rep', 'plot_name', 'plot_trees', '__end:plot_rep', '__end:crop_rep'])
            ->and(SurveyRow::query()->where('module_variant_id', $this->copy->id)->orderBy('position')->pluck('position')->all())->toBe(range(1, 8))
            ->and(resolvedText($this->form, 'crop', 'fr'))->toBe('Quelle culture ?')
            ->and(resolveForm($this->form)->row('area'))->toBeNull()
            ->and(resolvedText($this->otherForm, 'area', 'en'))->toBe('Area in hectares');
    });

    it('refuses the last question of a replacement, and changes nothing', function () {
        $closing = ownQuestionCopy($this->form, $this->template, 'closing');
        deleteOwnQuestion($this->form, ownQuestionRow($closing, 'hh_label'));
        clearStale($this->form);

        expectOwnQuestionRefused(fn () => deleteOwnQuestion($this->form, ownQuestionRow($closing, 'end_note')), OwnerContentRefused::REPLACEMENT_EMPTY);

        expect(ownQuestionNames($closing))->toBe(['end_note']);
    });

    it('refuses the last question of a replacement that would be left with only a repeat', function () {
        foreach (['crop', 'area', 'crop_uses', 'plot_name'] as $name) {
            deleteOwnQuestion($this->form, ownQuestionRow($this->copy, $name));
        }
        clearStale($this->form);

        expectOwnQuestionRefused(fn () => deleteOwnQuestion($this->form, ownQuestionRow($this->copy, 'plot_trees')), OwnerContentRefused::REPLACEMENT_EMPTY);
    });

    it('lets the last question of an own module go', function () {
        deleteOwnQuestion($this->form, ownQuestionRow($this->own, 'extra_one'));
        deleteOwnQuestion($this->form, ownQuestionRow($this->own, 'extra_two'));

        $empty = validateForm($this->form)->of(ProblemCode::ModuleEmpty);

        expect(ownQuestionNames($this->own))->toBe([])
            ->and($empty)->toHaveCount(1)
            ->and($empty[0]->params)->toBe(['module' => 'extra']);
    });
});
