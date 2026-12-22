<?php

/*
 * C4 design, section 7 (L21, L24, L25, L50, F5, D5): an owner replaces a template module that allows it with
 * content of its own, in its own form only. The replacement keeps the module's place, is flagged when the
 * template's content changes under it, and is either confirmed or discarded.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Stats4sd\OdkLink\Core\Actions\ConfirmReplacement;
use Stats4sd\OdkLink\Core\Actions\CopyModuleForOwner;
use Stats4sd\OdkLink\Core\Actions\DiscardReplacement;
use Stats4sd\OdkLink\Core\Actions\ReplaceModule;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Enums\ManagedBy;
use Stats4sd\OdkLink\Core\Events\ModuleReplacementChanged;
use Stats4sd\OdkLink\Core\Exceptions\OwnerContentRefused;
use Stats4sd\OdkLink\Core\Exceptions\OwnerMismatch;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedModule;
use Stats4sd\OdkLink\Core\Forms\Definition\ResolvedRow;
use Stats4sd\OdkLink\Core\Forms\ModuleContent;
use Stats4sd\OdkLink\Core\Forms\ModuleContentStore;
use Stats4sd\OdkLink\Core\Forms\ModuleRow;
use Stats4sd\OdkLink\Core\Forms\ProblemCode;
use Stats4sd\OdkLink\Core\Models\ChoiceList;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Module;
use Stats4sd\OdkLink\Core\Models\ModuleVariant;
use Stats4sd\OdkLink\Core\Models\SurveyRow;
use Stats4sd\OdkLink\Core\Models\Text;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Support\MorphAliases;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

function replacementCopy(Form $form, Module $module, ManagedBy $managedBy = ManagedBy::Team, ?Actor $by = null): ModuleVariant
{
    return app(CopyModuleForOwner::class)->handle($by ?? asSystem(), $form, $module, $managedBy);
}

/** @param  list<ModuleRow>  $rows */
function replacementReplace(Form $form, Module $module, array $rows, ManagedBy $managedBy = ManagedBy::Host, ?Actor $by = null): ModuleVariant
{
    return app(ReplaceModule::class)->handle($by ?? asSystem(), $form, $module, new ModuleContent($rows), $managedBy);
}

function replacementDiscard(Form $form, Module $module, ?Actor $by = null): void
{
    app(DiscardReplacement::class)->handle($by ?? asSystem(), $form, $module);
}

function replacementConfirm(Form $form, Module $module, ?Actor $by = null): ModuleVariant
{
    return app(ConfirmReplacement::class)->handle($by ?? asSystem(), $form, $module);
}

/** A question row labelled in English, and in French when a French label is given. */
function replacementQuestion(string $name, string $type = 'text', ?string $english = null, ?string $french = null): ModuleRow
{
    return new ModuleRow($name, $type, texts: ['label' => array_filter(['en' => $english ?? ucfirst($name), 'fr' => $french], fn (?string $text): bool => $text !== null)]);
}

/** The owner's replacement of the template module, or null when it has none. */
function replacementOf(Form $form, Module $module): ?ModuleVariant
{
    return ModuleVariant::query()->where('module_id', $module->getKey())->where('owner_id', $form->owner_id)->first();
}

/** The template's own content of the module. */
function replacementBase(Module $module): ModuleVariant
{
    return ModuleVariant::query()->where('module_id', $module->getKey())->whereNull('owner_id')->firstOrFail();
}

/** @return array<string, int> Row name => row id of the variant's rows, in order. */
function replacementRowIds(ModuleVariant $variant): array
{
    return SurveyRow::query()->where('module_variant_id', $variant->getKey())->orderBy('position')->pluck('id', 'name')->all();
}

/** @return array<int, array<string, mixed>> Every stored text of those rows, exactly as stored, by id. */
function replacementTextsOf(int ...$rowIds): array
{
    return DB::table('odk_texts')
        ->where('item_type', MorphAliases::aliasFor(SurveyRow::class))
        ->whereIn('item_id', $rowIds)
        ->orderBy('id')
        ->get()
        ->mapWithKeys(fn (object $text): array => [$text->id => (array) $text])
        ->all();
}

/** @return list<string> The names of the form's rows of one module, in order. */
function replacementResolvedNames(Form $form, string $moduleKey): array
{
    return array_map(fn (ResolvedRow $row): string => $row->name, resolveForm($form)->rowsOf($moduleKey));
}

/** Expects the refusal, and that it wrote and marked nothing. */
function expectReplacementRefused(Closure $call, string $reason): OwnerContentRefused
{
    $before = ownerRows();
    $refused = null;

    try {
        $call();
    } catch (OwnerContentRefused $caught) {
        $refused = $caught;
    }

    expect($refused?->reason())->toBe($reason)
        ->and(ownerRows())->toBe($before);

    return $refused;
}

/** The team's own module under the template, with its one variant. */
function replacementOwnModule(Form $form, Team $team): Module
{
    $module = Module::factory()->ownedBy($team)->create(['template_id' => $form->template_id, 'key' => 'extra', 'label' => 'Extra']);
    ModuleVariant::factory()->teamManaged()->create(['module_id' => $module->id]);

    return $module;
}

beforeEach(function () {
    prepareImports();

    $this->template = importedTemplate();

    foreach (['household', 'crops', 'closing'] as $key) {
        baseModule($this->template, $key)->update(['is_replaceable' => true]);
    }

    $this->household = baseModule($this->template, 'household');
    $this->crops = baseModule($this->template, 'crops');
    $this->closing = baseModule($this->template, 'closing');
    $this->fixed = baseModule($this->template, 'livelihoods');

    $this->team = Team::factory()->create();
    $this->otherTeam = Team::factory()->create();
    $this->form = formOf($this->template, $this->team);
    $this->otherForm = formOf($this->template, $this->otherTeam);
});

describe('every replacement action', function () {
    it('is guarded as a change to the form', function (string $action) {
        if ($action !== 'copy') {
            replacementCopy($this->form, $this->closing);
        }

        $call = match ($action) {
            'copy' => fn (Actor $by) => replacementCopy($this->form, $this->closing, by: $by),
            'replace' => fn (Actor $by) => replacementReplace($this->form, $this->closing, [replacementQuestion('farewell')], by: $by),
            'discard' => fn (Actor $by) => replacementDiscard($this->form, $this->closing, $by),
            'confirm' => fn (Actor $by) => replacementConfirm($this->form, $this->closing, $by),
        };

        expectGuarded($call, Ability::FormsManage, $this->form);

        expect(replacementResolvedNames($this->form, 'closing'))->toBe($action === 'replace' ? ['farewell'] : ['hh_label', 'end_note'])
            ->and(resolveForm($this->form)->module('closing')->source)->toBe($action === 'discard' ? ResolvedModule::TEMPLATE : ResolvedModule::REPLACEMENT);
    })->with(['copy', 'replace', 'discard', 'confirm']);

    it('refuses a module that is not this owner\'s under this template', function (string $action, string $whose) {
        $theirs = $whose === 'another template'
            ? tap(addTemplateModule(templateWithModules(['household']), 'closing', 2), fn (Module $module) => $module->update(['is_replaceable' => true]))
            : Module::factory()->ownedBy($this->otherTeam)->create(['template_id' => $this->template->id, 'key' => 'theirs']);
        replacementCopy($this->form, $this->closing);
        clearStale($this->form);
        $before = ownerRows();

        $call = match ($action) {
            'copy' => fn () => replacementCopy($this->form, $theirs),
            'replace' => fn () => replacementReplace($this->form, $theirs, [replacementQuestion('farewell')]),
            'discard' => fn () => replacementDiscard($this->form, $theirs),
            'confirm' => fn () => replacementConfirm($this->form, $theirs),
        };

        expect($call)->toThrow(OwnerMismatch::class)
            ->and(ownerRows())->toBe($before);
    })->with(['copy', 'replace', 'discard', 'confirm'])->with(['another template', 'another owner']);

    it('refuses to give content to a template module the administrator has not made replaceable', function (string $action, string $which) {
        $module = match ($which) {
            'fixed' => $this->fixed,
            'retired' => tap($this->crops, fn (Module $module) => $module->forceFill(['retired_at' => now()])->save()),
        };

        expectReplacementRefused(fn () => match ($action) {
            'copy' => replacementCopy($this->form, $module),
            'replace' => replacementReplace($this->form, $module, [replacementQuestion('farewell')]),
        }, OwnerContentRefused::MODULE_NOT_REPLACEABLE);
    })->with(['copy', 'replace'])->with(['fixed', 'retired']);
});

describe('CopyModuleForOwner', function () {
    it('copies the template\'s rows and text as the owner\'s content of the module', function (string $key) {
        $module = baseModule($this->template, $key);
        $base = replacementBase($module);
        $baseRows = SurveyRow::query()->where('module_variant_id', $base->id)->orderBy('position')->get();

        $copy = replacementCopy($this->form, $module);

        $rows = SurveyRow::query()->where('module_variant_id', $copy->id)->orderBy('position')->get();
        $comparable = fn (SurveyRow $row): array => $row->only(['name', 'type', 'position', 'path', 'choice_list_id', 'attachment_name', 'relevant', 'constraint', 'calculation', 'required', 'appearance', 'choice_filter', 'default', 'extra']);
        $texts = fn ($rows): array => Text::query()
            ->where('item_type', MorphAliases::aliasFor(SurveyRow::class))
            ->whereIn('item_id', $rows->modelKeys())
            ->get()
            ->map(fn (Text $text): string => implode('|', [$rows->find($text->item_id)->name, $text->field->value, $text->language_id, $text->text]))
            ->sort()->values()->all();

        expect($copy->only(['module_id', 'owner_id']))->toBe(['module_id' => $module->id, 'owner_id' => $this->team->id])
            ->and($copy->managed_by)->toBe(ManagedBy::Team)
            ->and($rows->modelKeys())->not->toBeEmpty()
            ->and(array_intersect($rows->modelKeys(), $baseRows->modelKeys()))->toBe([])
            ->and($rows->map($comparable)->all())->toEqual($baseRows->map($comparable)->all())
            ->and($texts($rows))->toBe($texts($baseRows))
            ->and(Text::query()->whereIn('item_id', $rows->modelKeys())->where('item_type', MorphAliases::aliasFor(SurveyRow::class))->pluck('owner_id')->unique()->all())->toBe([$this->team->id])
            ->and(Text::query()->whereIn('item_id', $baseRows->modelKeys())->where('item_type', MorphAliases::aliasFor(SurveyRow::class))->whereNotNull('owner_id')->count())->toBe(0);
    })->with(['household', 'crops', 'closing']);

    it('stores content that hashes as the template\'s, and records that hash as its base', function (string $key) {
        $module = baseModule($this->template, $key);
        $base = replacementBase($module);

        $copy = replacementCopy($this->form, $module)->refresh();

        expect(app(ModuleContentStore::class)->read($copy)->hash())->toBe($base->content_hash)
            ->and($copy->content_hash)->toBe($base->content_hash)
            ->and($copy->base_content_hash)->toBe($base->content_hash);
    })->with(['household', 'crops', 'closing']);

    it('makes the form use the replacement at the module\'s place, in this owner\'s form only', function () {
        $selections = selectionsOf($this->form);

        $copy = replacementCopy($this->form, $this->crops);

        $resolved = resolveForm($this->form)->module('crops');

        expect(resolvedModules($this->form))->toBe(['household', 'crops (replacement)', 'livelihoods', 'closing'])
            ->and([$resolved->source, $resolved->variantId, $resolved->managedBy, $resolved->baseChanged])->toBe([ResolvedModule::REPLACEMENT, $copy->id, ManagedBy::Team, false])
            ->and(replacementResolvedNames($this->form, 'crops'))->toBe(replacementResolvedNames($this->otherForm, 'crops'))
            ->and(resolvedText($this->form, 'plot_name', 'fr-SN'))->toBe('Nom du champ')
            ->and(selectionsOf($this->form))->toBe($selections)
            ->and(resolvedModules($this->otherForm))->toBe(['household', 'crops', 'livelihoods', 'closing'])
            ->and(validateForm($this->form)->codes())->toBe(validateForm($this->otherForm)->codes());
    });

    it('marks this owner\'s form, and no other form of the template', function () {
        replacementCopy($this->form, $this->closing);

        expect(staleReasons($this->form, $this->otherForm))->toBe([$this->form->id => MarkFormsStale::MODULE_REPLACEMENT, $this->otherForm->id => null]);
    });

    it('announces the replacement as created', function () {
        Event::fake([ModuleReplacementChanged::class]);

        replacementCopy($this->form, $this->closing);

        Event::assertDispatchedTimes(ModuleReplacementChanged::class, 1);
        Event::assertDispatched(fn (ModuleReplacementChanged $event): bool => [$event->formId, $event->moduleId, $event->ownerId, $event->change] === [$this->form->id, $this->closing->id, $this->team->id, 'created']);
    });

    it('can start a replacement the host maintains', function () {
        expect(replacementCopy($this->form, $this->closing, ManagedBy::Host)->refresh()->managed_by)->toBe(ManagedBy::Host);
    });

    it('refuses a second copy', function () {
        Event::fake([ModuleReplacementChanged::class]);
        replacementCopy($this->form, $this->closing);
        clearStale($this->form);

        expectReplacementRefused(fn () => replacementCopy($this->form, $this->closing), OwnerContentRefused::REPLACEMENT_EXISTS);

        Event::assertDispatchedTimes(ModuleReplacementChanged::class, 1);
    });

    it('lets each owner copy the same module', function () {
        replacementCopy($this->form, $this->closing);
        replacementCopy($this->otherForm, $this->closing);

        expect(ModuleVariant::query()->where('module_id', $this->closing->id)->whereNotNull('owner_id')->orderBy('owner_id')->pluck('owner_id')->all())->toBe([$this->team->id, $this->otherTeam->id]);
    });

    it('refuses the owner\'s own module, which has no template content to copy', function () {
        $own = replacementOwnModule($this->form, $this->team);

        expectReplacementRefused(fn () => replacementCopy($this->form, $own), OwnerContentRefused::MODULE_NOT_REPLACEABLE);
    });
});

describe('ReplaceModule', function () {
    it('makes the replacement from the content when the owner has none', function () {
        Event::fake([ModuleReplacementChanged::class]);
        $content = new ModuleContent([
            new ModuleRow('bye_group', 'begin group', texts: ['label' => ['en' => 'Goodbye']]),
            new ModuleRow('farewell', 'select_one region', ['required' => 'yes'], ['bind::odk:length' => '80'], ['label' => ['en' => 'Where next?', 'fr' => 'Où ensuite ?'], 'hint' => ['en' => 'Pick one']]),
            new ModuleRow('', 'end group'),
        ]);

        $variant = app(ReplaceModule::class)->handle(asSystem(), $this->form, $this->closing, $content)->refresh();

        $farewell = SurveyRow::query()->where('module_variant_id', $variant->id)->where('name', 'farewell')->sole();

        expect($variant->only(['module_id', 'owner_id', 'content_hash', 'base_content_hash']))->toBe([
            'module_id' => $this->closing->id,
            'owner_id' => $this->team->id,
            'content_hash' => $content->hash(),
            'base_content_hash' => replacementBase($this->closing)->content_hash,
        ])
            ->and($variant->managed_by)->toBe(ManagedBy::Host)
            ->and(app(ModuleContentStore::class)->read($variant)->hash())->toBe($content->hash())
            ->and(array_keys(replacementRowIds($variant)))->toBe(['bye_group', 'farewell', '__end:bye_group'])
            ->and($farewell->only(['path', 'choice_list_id', 'required']))->toBe(['path' => '/bye_group', 'choice_list_id' => baseList($this->template, 'region')->id, 'required' => 'yes'])
            ->and($farewell->extra)->toEqual([['header' => 'bind::odk:length', 'value' => '80']])
            ->and(resolvedModules($this->form))->toBe(['household', 'crops', 'livelihoods', 'closing (replacement)'])
            ->and(resolveForm($this->form)->module('closing')->managedBy)->toBe(ManagedBy::Host)
            ->and(resolvedText($this->form, 'farewell', 'fr'))->toBe('Où ensuite ?')
            ->and(resolvedModules($this->otherForm))->toBe(['household', 'crops', 'livelihoods', 'closing'])
            ->and(staleReasons($this->form, $this->otherForm))->toBe([$this->form->id => MarkFormsStale::MODULE_REPLACEMENT, $this->otherForm->id => null]);

        Event::assertDispatchedTimes(ModuleReplacementChanged::class, 1);
        Event::assertDispatched(fn (ModuleReplacementChanged $event): bool => [$event->formId, $event->moduleId, $event->ownerId, $event->change] === [$this->form->id, $this->closing->id, $this->team->id, 'created']);
    });

    it('refuses faulty content with every problem, and writes nothing', function (bool $hasReplacement) {
        if ($hasReplacement) {
            replacementCopy($this->form, $this->closing);
            clearStale($this->form);
        }

        Event::fake([ModuleReplacementChanged::class]);

        $refused = expectReplacementRefused(fn () => replacementReplace($this->form, $this->closing, [
            new ModuleRow('open_group', 'begin group'),
            new ModuleRow('bad name', 'text', texts: ['label' => ['x-none' => 'Nowhere']]),
            new ModuleRow('twice', 'select_one nowhere'),
            new ModuleRow('twice', ''),
            new ModuleRow('captioned', 'text', texts: ['caption' => ['en' => 'C']]),
        ]), OwnerContentRefused::CONTENT_UNBALANCED);

        expect($refused->problems)->toEqualCanonicalizing([
            ['reason' => OwnerContentRefused::CONTENT_UNBALANCED, 'params' => ['position' => 5]],
            ['reason' => OwnerContentRefused::QUESTION_NAME_INVALID, 'params' => ['name' => 'bad name']],
            ['reason' => OwnerContentRefused::LANGUAGE_UNKNOWN, 'params' => ['language' => 'x-none']],
            ['reason' => OwnerContentRefused::QUESTION_NAME_TAKEN, 'params' => ['name' => 'twice']],
            ['reason' => OwnerContentRefused::QUESTION_TYPE_MISSING, 'params' => ['name' => 'twice']],
            ['reason' => OwnerContentRefused::TEXT_FIELD_UNKNOWN, 'params' => ['field' => 'caption']],
            ['reason' => OwnerContentRefused::LIST_UNKNOWN, 'params' => ['list' => 'nowhere']],
        ])
            ->and($refused->messages())->toHaveCount(7);

        Event::assertNotDispatched(ModuleReplacementChanged::class);
    })->with(['with no replacement yet' => [false], 'over a replacement' => [true]]);

    it('refuses content with no question', function () {
        $refused = expectReplacementRefused(fn () => replacementReplace($this->form, $this->closing, []), OwnerContentRefused::REPLACEMENT_EMPTY);

        expect($refused->problems)->toBe([['reason' => OwnerContentRefused::REPLACEMENT_EMPTY, 'params' => []]]);
    });

    it('refuses a list that neither the template nor the owner has', function (string $which) {
        match ($which) {
            'no such list' => null,
            'another owner\'s list' => ChoiceList::factory()->ownedBy($this->otherTeam)->create(['template_id' => $this->template->id, 'list_name' => 'colours']),
            'a list of another template' => ChoiceList::factory()->create(['template_id' => templateWithModules(['household'])->id, 'list_name' => 'colours']),
            'a list that has left the template' => ChoiceList::factory()->retired()->create(['template_id' => $this->template->id, 'list_name' => 'colours']),
        };

        $refused = expectReplacementRefused(fn () => replacementReplace($this->form, $this->closing, [replacementQuestion('colour', 'select_one colours')]), OwnerContentRefused::LIST_UNKNOWN);

        expect($refused->problems)->toBe([['reason' => OwnerContentRefused::LIST_UNKNOWN, 'params' => ['list' => 'colours']]]);
    })->with(['no such list', 'another owner\'s list', 'a list of another template', 'a list that has left the template']);

    it('points a select at the template\'s list, or at the owner\'s own', function () {
        $own = ChoiceList::factory()->ownedBy($this->team)->create(['template_id' => $this->template->id, 'list_name' => 'colours']);
        ChoiceList::factory()->ownedBy($this->otherTeam)->create(['template_id' => $this->template->id, 'list_name' => 'colours']);

        $variant = replacementReplace($this->form, $this->closing, [
            replacementQuestion('colour', 'select_one colours'),
            replacementQuestion('home_region', 'select_multiple region'),
        ]);

        expect(SurveyRow::query()->where('module_variant_id', $variant->id)->orderBy('position')->pluck('choice_list_id', 'name')->all())
            ->toBe(['colour' => $own->id, 'home_region' => baseList($this->template, 'region')->id]);
    });

    it('keeps a row whose name stays, with its text, and adds and removes the others with theirs', function () {
        $variant = replacementReplace($this->form, $this->closing, [
            replacementQuestion('kept', 'text', 'Kept', 'Gardé'),
            replacementQuestion('removed', 'text', 'Removed', 'Retiré'),
        ]);
        $ids = replacementRowIds($variant);
        $keptRow = SurveyRow::query()->findOrFail($ids['kept']);
        $senegalese = setOwnerText($this->form, $keptRow, 'fr-SN', 'Conservé');
        $keptTexts = replacementTextsOf($ids['kept']);
        clearStale($this->form);
        $this->travel(1)->hours();
        Event::fake([ModuleReplacementChanged::class]);

        // What the owner has now, with one question taken out and another put first.
        $current = app(ModuleContentStore::class)->read($variant->refresh())->moduleRows();
        $returned = replacementReplace($this->form, $this->closing, [replacementQuestion('added', 'integer', 'Added'), $current[0]]);

        $after = replacementRowIds($variant);

        expect($returned->is($variant))->toBeTrue()
            ->and(array_keys($after))->toBe(['added', 'kept'])
            ->and($after['kept'])->toBe($ids['kept'])
            ->and($after['added'])->not->toBeIn($ids)
            ->and(replacementTextsOf($ids['kept']))->toBe($keptTexts)
            ->and(Text::query()->whereKey($senegalese->id)->value('text'))->toBe('Conservé')
            ->and(SurveyRow::query()->whereKey($ids['removed'])->exists())->toBeFalse()
            ->and(replacementTextsOf($ids['removed']))->toBe([])
            ->and(replacementResolvedNames($this->form, 'closing'))->toBe(['added', 'kept'])
            ->and(resolvedText($this->form, 'kept', 'fr'))->toBe('Gardé')
            ->and(resolvedText($this->form, 'kept', 'fr-SN'))->toBe('Conservé')
            ->and($variant->refresh()->content_hash)->toBe(app(ModuleContentStore::class)->read($variant)->hash())
            ->and(staleReasons($this->form))->toBe([$this->form->id => MarkFormsStale::MODULE_REPLACEMENT]);

        Event::assertDispatchedTimes(ModuleReplacementChanged::class, 1);
        Event::assertDispatched(fn (ModuleReplacementChanged $event): bool => [$event->formId, $event->moduleId, $event->ownerId, $event->change] === [$this->form->id, $this->closing->id, $this->team->id, 'changed']);
    });

    it('writes the text the content gives for a kept row, and keeps the owner\'s text it does not mention', function () {
        $variant = replacementReplace($this->form, $this->closing, [replacementQuestion('kept', 'text', 'Kept', 'Gardé')]);
        $rowId = replacementRowIds($variant)['kept'];

        replacementReplace($this->form, $this->closing, [new ModuleRow('kept', 'text', texts: ['label' => ['en' => 'Kept on'], 'hint' => ['en' => 'A hint']])]);

        expect(array_map(fn (array $text): string => "{$text['field']}|{$text['text']}|{$text['owner_id']}", array_values(replacementTextsOf($rowId))))
            ->toEqualCanonicalizing(["label|Kept on|{$this->team->id}", "label|Gardé|{$this->team->id}", "hint|A hint|{$this->team->id}"]);
    });

    it('writes nothing, marks nothing and announces nothing for the content the owner already has', function () {
        $rows = fn (): array => [
            new ModuleRow('bye_group', 'begin group', ['appearance' => 'field-list'], texts: ['label' => ['en' => 'Goodbye']]),
            new ModuleRow('farewell', 'select_one region', ['required' => 'yes'], ['zeta' => '1', 'alpha' => '2'], ['label' => ['en' => 'Where next?', 'fr' => 'Où ensuite ?'], 'hint' => ['en' => 'Pick one']]),
            new ModuleRow('', 'end group'),
        ];
        replacementReplace($this->form, $this->closing, $rows());
        clearStale($this->form);
        $this->travel(1)->hours();
        Event::fake([ModuleReplacementChanged::class]);
        $before = ownerRows();

        replacementReplace($this->form, $this->closing, $rows());

        expect(ownerRows())->toBe($before)
            ->and(staleReasons($this->form))->toBe([$this->form->id => null]);

        Event::assertNotDispatched(ModuleReplacementChanged::class);
    });

    it('writes nothing for the template\'s own content given over a copy of it', function () {
        replacementCopy($this->form, $this->crops);
        clearStale($this->form);
        $this->travel(1)->hours();
        Event::fake([ModuleReplacementChanged::class]);
        $before = ownerRows();

        app(ReplaceModule::class)->handle(asSystem(), $this->form, $this->crops, app(ModuleContentStore::class)->read(replacementBase($this->crops)), ManagedBy::Team);

        expect(ownerRows())->toBe($before);

        Event::assertNotDispatched(ModuleReplacementChanged::class);
    });

    it('hands a replacement to the host without marking the form when the content is the same', function () {
        $variant = replacementCopy($this->form, $this->closing);
        clearStale($this->form);
        Event::fake([ModuleReplacementChanged::class]);

        app(ReplaceModule::class)->handle(asSystem(), $this->form, $this->closing, app(ModuleContentStore::class)->read($variant), ManagedBy::Host);

        expect($variant->refresh()->managed_by)->toBe(ManagedBy::Host)
            ->and(staleReasons($this->form))->toBe([$this->form->id => null]);

        Event::assertNotDispatched(ModuleReplacementChanged::class);
    });

    it('leaves another owner\'s replacement of the same module and its form untouched', function () {
        replacementCopy($this->form, $this->closing);
        $theirs = replacementCopy($this->otherForm, $this->closing);
        clearStale($this->form, $this->otherForm);
        $this->travel(1)->hours();
        $theirContent = fn (): array => [
            DB::table('odk_module_variants')->where('id', $theirs->id)->get()->map(fn (object $row): array => (array) $row)->all(),
            DB::table('odk_survey_rows')->where('module_variant_id', $theirs->id)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
            DB::table('odk_texts')->where('owner_id', $this->otherTeam->id)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
        ];
        $before = $theirContent();

        replacementReplace($this->form, $this->closing, [replacementQuestion('end_note', 'note', 'Goodbye'), replacementQuestion('farewell')]);

        expect($theirContent())->toBe($before)
            ->and(replacementResolvedNames($this->form, 'closing'))->toBe(['end_note', 'farewell'])
            ->and(replacementResolvedNames($this->otherForm, 'closing'))->toBe(['hh_label', 'end_note'])
            ->and(resolvedText($this->otherForm, 'end_note', 'en'))->toBe('Thank you')
            ->and(staleReasons($this->form, $this->otherForm))->toBe([$this->form->id => MarkFormsStale::MODULE_REPLACEMENT, $this->otherForm->id => null]);
    });

    it('gives new content to the owner\'s own module, which may be left with no question', function () {
        $own = replacementOwnModule($this->form, $this->team);
        $variant = ModuleVariant::query()->where('module_id', $own->id)->sole();
        Event::fake([ModuleReplacementChanged::class]);

        $returned = replacementReplace($this->form, $own, [replacementQuestion('extra_one'), replacementQuestion('extra_two')]);
        $filled = array_keys(replacementRowIds($variant));
        replacementReplace($this->form, $own, []);

        expect($returned->is($variant))->toBeTrue()
            ->and($filled)->toBe(['extra_one', 'extra_two'])
            ->and(replacementRowIds($variant))->toBe([])
            ->and(ModuleVariant::query()->where('module_id', $own->id)->count())->toBe(1)
            ->and(staleReasons($this->form, $this->otherForm))->toBe([$this->form->id => MarkFormsStale::MODULE_REPLACEMENT, $this->otherForm->id => null]);

        Event::assertNotDispatched(ModuleReplacementChanged::class);
    });
});

describe('a replacement whose template content has changed', function () {
    beforeEach(function () {
        // In `template-v2.xlsx` the household module renames a question; the closing module is as it was.
        $this->replacement = replacementCopy($this->form, $this->household);
        $this->unaffected = replacementCopy($this->form, $this->closing);
        $this->baseBefore = replacementBase($this->household)->content_hash;

        expect(importWorkbook($this->template, workbookPath('template-v2.xlsx'))->status)->toBe(OperationStatus::Succeeded);

        clearStale($this->form, $this->otherForm);
    });

    it('is flagged, and the owner\'s content stays as it was', function () {
        $definition = resolveForm($this->form);
        $warnings = validateForm($this->form)->of(ProblemCode::ReplacementBaseChanged);

        expect(replacementBase($this->household)->content_hash)->not->toBe($this->baseBefore)
            ->and($this->replacement->refresh()->base_content_hash)->toBe($this->baseBefore)
            ->and($definition->module('household')->source)->toBe(ResolvedModule::REPLACEMENT)
            ->and($definition->module('household')->baseChanged)->toBeTrue()
            ->and($definition->module('closing')->baseChanged)->toBeFalse()
            ->and($warnings)->toHaveCount(1)
            ->and($warnings[0]->isBlocking())->toBeFalse()
            ->and(replacementResolvedNames($this->form, 'household'))->toContain('n_children')->not->toContain('n_under5')
            ->and(replacementResolvedNames($this->otherForm, 'household'))->toContain('n_under5')->not->toContain('n_children')
            ->and(validateForm($this->otherForm)->of(ProblemCode::ReplacementBaseChanged))->toBe([]);
    });

    it('is no longer flagged once confirmed, and confirming does not mark the form', function () {
        $this->travel(1)->hours();
        $rows = fn (): array => DB::table('odk_survey_rows')->where('module_variant_id', $this->replacement->id)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
        $before = $rows();

        $returned = replacementConfirm($this->form, $this->household);

        expect($returned->is($this->replacement))->toBeTrue()
            ->and($this->replacement->refresh()->base_content_hash)->toBe(replacementBase($this->household)->content_hash)
            ->and(resolveForm($this->form)->module('household')->source)->toBe(ResolvedModule::REPLACEMENT)
            ->and(resolveForm($this->form)->module('household')->baseChanged)->toBeFalse()
            ->and(validateForm($this->form)->of(ProblemCode::ReplacementBaseChanged))->toBe([])
            ->and($rows())->toBe($before)
            ->and(staleReasons($this->form, $this->otherForm))->toBe([$this->form->id => null, $this->otherForm->id => null]);
    });

    it('gives the form the template\'s new content once discarded', function () {
        replacementDiscard($this->form, $this->household);

        expect(resolveForm($this->form)->module('household')->source)->toBe(ResolvedModule::TEMPLATE)
            ->and(replacementResolvedNames($this->form, 'household'))->toBe(replacementResolvedNames($this->otherForm, 'household'))
            ->and(validateForm($this->form)->of(ProblemCode::ReplacementBaseChanged))->toBe([]);
    });
});

describe('ConfirmReplacement', function () {
    it('refuses a module the owner has not replaced', function () {
        replacementCopy($this->otherForm, $this->closing);
        clearStale($this->otherForm);

        expectReplacementRefused(fn () => replacementConfirm($this->form, $this->closing), OwnerContentRefused::NO_REPLACEMENT);
    });

    it('refuses the owner\'s own module', function () {
        $own = replacementOwnModule($this->form, $this->team);

        expectReplacementRefused(fn () => replacementConfirm($this->form, $own), OwnerContentRefused::NO_REPLACEMENT);
    });

    it('writes nothing for a replacement whose base has not changed', function () {
        replacementCopy($this->form, $this->closing);
        clearStale($this->form);
        $this->travel(1)->hours();
        $before = ownerRows();

        replacementConfirm($this->form, $this->closing);

        expect(ownerRows())->toBe($before);
    });
});

describe('DiscardReplacement', function () {
    it('removes the replacement, its rows and their text, and the form takes the template\'s content again', function () {
        $variant = replacementReplace($this->form, $this->closing, [replacementQuestion('farewell', 'text', 'Farewell', 'Adieu'), replacementQuestion('end_note', 'note', 'Goodbye')]);
        $rowIds = array_values(replacementRowIds($variant));
        $theirs = replacementCopy($this->otherForm, $this->closing);
        $theirRows = replacementRowIds($theirs);
        $theirTexts = replacementTextsOf(...array_values($theirRows));
        $templateTexts = DB::table('odk_texts')->whereNull('owner_id')->count();
        clearStale($this->form, $this->otherForm);
        Event::fake([ModuleReplacementChanged::class]);

        replacementDiscard($this->form, $this->closing);

        expect(ModuleVariant::query()->whereKey($variant->id)->exists())->toBeFalse()
            ->and(SurveyRow::query()->whereKey($rowIds)->count())->toBe(0)
            ->and(replacementTextsOf(...$rowIds))->toBe([])
            ->and(Text::query()->where('owner_id', $this->team->id)->count())->toBe(0)
            ->and(DB::table('odk_texts')->whereNull('owner_id')->count())->toBe($templateTexts)
            ->and(resolvedModules($this->form))->toBe(['household', 'crops', 'livelihoods', 'closing'])
            ->and(replacementResolvedNames($this->form, 'closing'))->toBe(['hh_label', 'end_note'])
            ->and(resolvedText($this->form, 'end_note', 'en'))->toBe('Thank you')
            ->and(replacementRowIds($theirs))->toBe($theirRows)
            ->and(replacementTextsOf(...array_values($theirRows)))->toBe($theirTexts)
            ->and(resolvedModules($this->otherForm))->toBe(['household', 'crops', 'livelihoods', 'closing (replacement)'])
            ->and(staleReasons($this->form, $this->otherForm))->toBe([$this->form->id => MarkFormsStale::MODULE_REPLACEMENT, $this->otherForm->id => null]);

        Event::assertDispatchedTimes(ModuleReplacementChanged::class, 1);
        Event::assertDispatched(fn (ModuleReplacementChanged $event): bool => [$event->formId, $event->moduleId, $event->ownerId, $event->change] === [$this->form->id, $this->closing->id, $this->team->id, 'discarded']);
    });

    it('lets the owner copy the module again afterwards', function () {
        replacementCopy($this->form, $this->closing);
        replacementDiscard($this->form, $this->closing);

        replacementCopy($this->form, $this->closing);

        expect(resolvedModules($this->form))->toBe(['household', 'crops', 'livelihoods', 'closing (replacement)']);
    });

    it('writes nothing, marks nothing and announces nothing when the owner has no replacement', function () {
        replacementCopy($this->otherForm, $this->closing);
        clearStale($this->otherForm);
        $this->travel(1)->hours();
        Event::fake([ModuleReplacementChanged::class]);
        $before = ownerRows();

        replacementDiscard($this->form, $this->closing);

        expect(ownerRows())->toBe($before)
            ->and(resolvedModules($this->otherForm))->toBe(['household', 'crops', 'livelihoods', 'closing (replacement)']);

        Event::assertNotDispatched(ModuleReplacementChanged::class);
    });

    it('refuses the owner\'s own module, which has nothing to fall back to', function () {
        $own = replacementOwnModule($this->form, $this->team);

        expectReplacementRefused(fn () => replacementDiscard($this->form, $own), OwnerContentRefused::NO_REPLACEMENT);

        expect(Module::query()->whereKey($own->id)->exists())->toBeTrue();
    });
});
