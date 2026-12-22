<?php

/*
 * C6 design, sections 3.5 to 3.7: the two hashes that say whether a build of these inputs already exists,
 * and the manifest a build records.
 *
 * - L67: an unchanged form, an identical re-import and an owner's copy of the template's content hash alike.
 * - L89: a changed CSV and a replaced file change the hash; a new day, revision or version does not.
 * - M1: a mapping-only change moves the mapping hash alone.
 * - L90: the manifest keeps the codes, labels, the owner's additions and the exclusions of its version.
 */

use Illuminate\Support\Facades\DB;
use Stats4sd\OdkLink\Core\Actions\AddOwnerChoice;
use Stats4sd\OdkLink\Core\Actions\CopyModuleForOwner;
use Stats4sd\OdkLink\Core\Actions\HideChoice;
use Stats4sd\OdkLink\Core\Actions\SetChoiceListSettings;
use Stats4sd\OdkLink\Core\Actions\SetDataMapping;
use Stats4sd\OdkLink\Core\Actions\SetModuleSettings;
use Stats4sd\OdkLink\Core\Actions\SetOwnerLanguages;
use Stats4sd\OdkLink\Core\Contracts\ChoiceListCsv;
use Stats4sd\OdkLink\Core\Forms\Build\BuildInputs;
use Stats4sd\OdkLink\Core\Models\DataTable;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\FixedChoiceListCsv;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookEditor;

beforeEach(fn () => prepareImports());

it('gives the same hash for the same form on another day, revision, operation and version', function () {
    [$form, $template] = buildableForm();
    $before = buildInputsOf($form);
    $revision = $template->refresh()->current_revision_id;

    $this->travel(40)->days();
    // The same cells saved again: another file, another checksum, another revision, the same content.
    importWorkbook($template, WorkbookEditor::open(workbookPath('template-v1.xlsx'))->save());
    $form->forceFill(['updated_at' => now()])->save();
    $after = buildInputsOf($form);

    expect($template->refresh()->current_revision_id)->not->toBe($revision)
        ->and($after->manifest['form']['template_revision_id'])->not->toBe($before->manifest['form']['template_revision_id'])
        ->and($after->inputHash)->toBe($before->inputHash)
        ->and($after->mappingHash)->toBe($before->mappingHash)
        ->and($before->inputHash)->toMatch('/^[0-9a-f]{64}$/')
        ->and($before->mappingHash)->not->toBe($before->inputHash);
});

it('changes when a generated CSV\'s bytes change', function () {
    [$form] = buildableForm();
    $before = buildInputsOf($form);

    FixedChoiceListCsv::install(new ChoiceListCsv(['name', 'label'], [['dakar', 'Dakar']]));
    $first = buildInputsOf($form);
    FixedChoiceListCsv::install(new ChoiceListCsv(['name', 'label'], [['dakar', 'Dakar'], ['thies', 'Thiès']]));
    $second = buildInputsOf($form);

    expect($first->inputHash)->not->toBe($before->inputHash)
        ->and($second->inputHash)->not->toBe($first->inputHash)
        ->and($second->mappingHash)->toBe($before->mappingHash)
        // Nothing of the workbook changed: the file alone moved the hash.
        ->and(writtenWorkbook($second->manifest))->toBe(writtenWorkbook($before->manifest));
});

it('changes when a referenced file changes', function () {
    [$form, $template] = buildableForm();
    $before = buildInputsOf($form);

    supplyFile($template, 'logo.png', 'another picture');
    $replaced = buildInputsOf($form);
    supplyFile($template, 'logo.png', 'bytes of logo.png');

    expect($replaced->inputHash)->not->toBe($before->inputHash)
        ->and(buildInputsOf($form)->inputHash)->toBe($before->inputHash);
});

it('changes the input hash, and not the mapping hash, when what reaches ODK Central changes', function (Closure $change) {
    [$form, $template, $team] = buildableForm();
    $before = buildInputsOf($form);

    $change($form, $template, $team);
    $after = buildInputsOf($form);

    expect($after->inputHash)->not->toBe($before->inputHash)
        ->and($after->mappingHash)->toBe($before->mappingHash);
})->with([
    'a label' => [fn (Form $form, Template $template) => setOwnerText($form, baseRow($template, 'region'), 'fr', 'Zone')],
    'the order of two choices' => [function (Form $form, Template $template) {
        [$first, $second] = DB::table('odk_choices')->where('choice_list_id', baseList($template, 'region')->id)->orderBy('position')->get()->all();
        DB::table('odk_choices')->where('id', $first->id)->update(['position' => $second->position]);
        DB::table('odk_choices')->where('id', $second->id)->update(['position' => $first->position]);
    }],
    'the order of the languages' => [fn (Form $form, Template $template, Team $team) => app(SetOwnerLanguages::class)->handle(
        asSystem(),
        $team,
        array_map(fn (string $tag): int => Language::query()->where('tag', $tag)->sole()->id, ['en', 'fr-SN', 'fr']),
    )],
    'the name of a language' => [fn () => Language::query()->where('tag', 'fr')->update(['name' => 'Français'])],
    'a setting' => [fn (Form $form, Template $template) => $template->forceFill(['settings' => [...$template->refresh()->settings, 'style' => 'pages']])->save()],
    'the title' => [fn (Form $form) => $form->forceFill(['title' => 'Another title'])->save()],
    'an expression' => [fn (Form $form, Template $template) => DB::table('odk_survey_rows')->where('id', baseRow($template, 'location')->id)->update(['relevant' => '${hh_size} > 2'])],
    'another column' => [fn (Form $form, Template $template) => DB::table('odk_survey_rows')->where('id', baseRow($template, 'respondent_name')->id)->update(['extra' => json_encode([['header' => 'bind::odk:length', 'value' => '120']])])],
    'an owner\'s choice' => [function (Form $form, Template $template) {
        $list = app(SetChoiceListSettings::class)->handle(asSystem(), baseList($template, 'region'), true, true);
        app(AddOwnerChoice::class)->handle(asSystem(), $form, $list, 'east', ['en' => 'East', 'fr' => 'Est', 'fr-SN' => 'Est']);
    }],
]);

it('gives an owner variant identical to the template\'s content the same hash', function () {
    [$form, $template] = buildableForm();
    $before = buildInputsOf($form);
    $module = app(SetModuleSettings::class)->handle(asSystem(), baseModule($template, 'household'), false, true);

    app(CopyModuleForOwner::class)->handle(asSystem(), $form, $module);
    $after = buildInputsOf($form);

    expect(resolvedModules($form))->toContain('household (replacement)')
        ->and(array_column($after->manifest['modules'], 'variant_id'))->not->toBe(array_column($before->manifest['modules'], 'variant_id'))
        ->and($after->inputHash)->toBe($before->inputHash);
});

it('changes only the mapping hash for a mapping-only change', function () {
    [$form, $template] = buildableForm();
    $before = buildInputsOf($form);

    app(SetDataMapping::class)->handle(asSystem(), $template, '/asset_rep', DataTable::factory()->create());
    $after = buildInputsOf($form);

    expect($after->inputHash)->toBe($before->inputHash)
        ->and($after->mappingHash)->not->toBe($before->mappingHash)
        ->and(writtenWorkbook($after->manifest))->toBe(writtenWorkbook($before->manifest));
});

it('hashes a manifest read back from its JSON column to the hash it was stored with', function () {
    [$form] = buildableForm();

    $build = snapshotOf($form)->build->fresh();

    expect(BuildInputs::inputHashOf($build->manifest))->toBe($build->input_hash)
        ->and(BuildInputs::mappingHashOf($build->mapping))->toBe($build->mapping_hash);
});

it('records in the manifest the codes, the owner\'s additions and the exclusions of its version', function () {
    [$form, $template, $team] = buildableForm();
    $list = app(SetChoiceListSettings::class)->handle(asSystem(), baseList($template, 'region'), true, true);
    $added = app(AddOwnerChoice::class)->handle(asSystem(), $form, $list, 'east', ['en' => 'East', 'fr' => 'Est', 'fr-SN' => 'Est']);
    $hidden = baseChoice($template, 'region', 'south');
    app(HideChoice::class)->handle(asSystem(), $form, $hidden);

    $inputs = buildInputsOf($form);
    $manifest = $inputs->manifest;
    $region = collect($manifest['choice_lists'])->firstWhere('list_name', 'region');

    expect(array_keys($manifest))->toBe(['manifest', 'form', 'languages', 'default_language', 'settings', 'modules', 'rows', 'choice_lists', 'attachments', 'warnings'])
        ->and($manifest['manifest'])->toBe(1)
        ->and($manifest['form'])->toBe([
            'id' => $form->id,
            'owner_id' => $team->id,
            'template_id' => $template->id,
            'template_revision_id' => $template->refresh()->current_revision_id,
            'central_form_id' => $form->central_form_id,
            'title' => $form->title,
        ])
        ->and(array_column($manifest['languages'], 'tag'))->toBe(['en', 'fr', 'fr-SN'])
        ->and($manifest['default_language'])->toBe('en')
        ->and($manifest['settings'])->not->toHaveKey('version')
        ->and(array_column($manifest['modules'], 'source', 'key'))->toBe(['household' => 'template', 'crops' => 'template', 'livelihoods' => 'template', 'closing' => 'template'])
        ->and(array_keys($manifest['rows'][0]))->toBe(['id', 'module_key', 'name', 'type', 'base_type', 'closing', 'path', 'columns', 'extra', 'list', 'attachment', 'texts'])
        ->and(array_keys($region))->toBe(['id', 'list_name', 'owner', 'extra_fields', 'choices', 'hidden'])
        ->and(array_map(fn (array $choice): array => [$choice['id'], $choice['name'], $choice['origin'], $choice['texts']['label']['fr']], $region['choices']))->toBe([
            [baseChoice($template, 'region', 'north')->id, 'north', 'template', 'Nord'],
            [$added->id, 'east', 'owner', 'Est'],
        ])
        ->and($region['hidden'])->toBe([['id' => $hidden->id, 'name' => 'south', 'filter_key' => '']])
        ->and(array_column($manifest['attachments'], 'delivery', 'name'))->toBe(['farms.csv' => 'upload', 'logo.png' => 'upload', 'villages.csv' => 'upload'])
        ->and(array_keys($manifest['attachments'][0]))->toBe(['name', 'source', 'delivery', 'sha256', 'md5', 'bytes', 'list'])
        ->and($inputs->mapping[0])->toMatchArray(['path' => '', 'owner_repeat' => false])
        ->and(array_keys($inputs->mapping[0]['variables'][0]))->toBe(['name', 'variable_id', 'type', 'list_name'])
        ->and(json_encode($manifest))->toBeJson();
});
