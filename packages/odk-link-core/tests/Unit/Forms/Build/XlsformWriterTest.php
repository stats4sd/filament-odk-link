<?php

/*
 * C6 design, section 3.2: the XLSForm workbook of a build is written from its manifest alone, every cell a
 * string, and read back here with the workbook reader of the import.
 *
 * - L01: each list once. L02: a missing text is a blank cell. L03, L04: choices in the form's order, the
 *   owner's last. L05: a hidden choice is absent.
 * - L28, L29, U28: the settings row carries the form's own id and title, the default language only when
 *   it is one of the form's, and the template's instance name only when the form has its questions.
 * - F11: `0`, `007` and a value that starts with `=` reach the file as authored.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use Stats4sd\OdkLink\Core\Actions\AddOwnerChoice;
use Stats4sd\OdkLink\Core\Actions\HideChoice;
use Stats4sd\OdkLink\Core\Actions\SetChoiceListSettings;
use Stats4sd\OdkLink\Core\Actions\SetOwnerLanguages;
use Stats4sd\OdkLink\Core\Forms\Build\XlsformWriter;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

/**
 * A small manifest in the shape `ManifestBuilder` writes, for the rules that need no stored form.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function writerManifest(array $overrides = []): array
{
    return [
        'manifest' => 1,
        'form' => ['id' => 1, 'owner_id' => 1, 'template_id' => 1, 'template_revision_id' => 1, 'central_form_id' => 'template_abc', 'title' => 'Household survey 2026'],
        'languages' => [['id' => 1, 'tag' => 'en', 'name' => 'English'], ['id' => 2, 'tag' => 'fr', 'name' => 'French']],
        'default_language' => 'en',
        'settings' => ['form_title' => 'Household survey 2026', 'form_id' => 'template_abc'],
        'modules' => [],
        'rows' => [writerRow('age', 'integer', ['label' => ['en' => 'Age', 'fr' => 'Âge']])],
        'choice_lists' => [],
        'attachments' => [],
        'warnings' => [],
        ...$overrides,
    ];
}

/**
 * @param  array<string, array<string, string>>  $texts
 * @param  array<string, ?string>  $columns
 * @param  list<array{header: string, value: string}>  $extra
 * @return array<string, mixed>
 */
function writerRow(string $name, string $type, array $texts = [], array $columns = [], array $extra = [], ?string $list = null): array
{
    $baseType = str_replace(' ', '_', explode(' ', $type)[0] === 'begin' || explode(' ', $type)[0] === 'end' ? implode('_', array_slice(explode(' ', $type), 0, 2)) : explode(' ', $type)[0]);

    return [
        'id' => crc32($name),
        'module_key' => 'people',
        'name' => $name,
        'type' => $type,
        'base_type' => $baseType,
        'closing' => str_starts_with($name, '__end:'),
        'path' => '',
        'columns' => $columns,
        'extra' => $extra,
        'list' => $list,
        'attachment' => null,
        'texts' => $texts,
    ];
}

describe('the survey sheet', function () {
    it('writes the columns in the order of the design: type, name, text by field and language, expressions in use, then other columns', function () {
        $workbook = writtenWorkbook(writerManifest(['rows' => [
            writerRow('age', 'integer', ['hint' => ['en' => 'In years'], 'label' => ['en' => 'Age', 'fr' => 'Âge']], ['constraint' => '. > 0', 'relevant' => null], [['header' => 'bind::odk:length', 'value' => '3']]),
            writerRow('photo', 'image', ['label' => ['en' => 'Photo', 'fr' => 'Photo'], 'big_image' => ['en' => 'big.png']], ['appearance' => 'new', 'parameters' => 'max-pixels=1024'], [['header' => 'body::accept', 'value' => 'image/*']]),
        ]]));

        expect(array_keys($workbook))->toBe(['survey', 'choices', 'settings'])
            ->and($workbook['survey']['headers'])->toBe([
                'type', 'name',
                'label::English (en)', 'label::French (fr)',
                'hint::English (en)', 'hint::French (fr)',
                'media::big-image::English (en)', 'media::big-image::French (fr)',
                'constraint', 'appearance', 'parameters',
                'bind::odk:length', 'body::accept',
            ])
            ->and($workbook['survey']['rows'][0])->toBe([
                'type' => 'integer', 'name' => 'age', 'label::English (en)' => 'Age', 'label::French (fr)' => 'Âge',
                'hint::English (en)' => 'In years', 'constraint' => '. > 0', 'bind::odk:length' => '3',
            ]);
    });

    it('writes each text under label::Name (tag) for every language of the form', function () {
        prepareImports();
        [$form] = buildableForm();

        $workbook = writtenWorkbook(buildInputsOf($form)->manifest);

        expect(writtenRows($workbook, 'survey', 'name', 'district')[0])->toMatchArray([
            'type' => 'select_one district',
            'label::Language en (en)' => 'District',
            'label::Language fr (fr)' => 'District',
            'label::Language fr-SN (fr-SN)' => 'Département',
            'choice_filter' => 'region=${region}',
        ])
            ->and(writtenRows($workbook, 'survey', 'name', 'livelihoods_note')[0])->toHaveKey('media::image::Language en (en)', 'logo.png')
            ->and($workbook['survey']['headers'])->not->toContain('module');
    });

    it('leaves a missing text blank and never fills it from another language', function () {
        prepareImports();
        [$form] = buildableForm();

        $hhSize = writtenRows(writtenWorkbook(buildInputsOf($form)->manifest), 'survey', 'name', 'hh_size')[0];

        expect($hhSize)->toHaveKey('hint::Language fr (fr)', 'Comptez toutes les personnes qui dorment ici')
            ->and($hhSize)->not->toHaveKey('hint::Language fr-SN (fr-SN)');
    });

    it('keeps a zero, leading zeros, a long number and a value that starts with an equals sign as authored', function () {
        $manifest = writerManifest(['rows' => [
            writerRow('count', 'integer', ['label' => ['en' => '0', 'fr' => '=SUM(1,2)']], ['default' => '0', 'constraint' => '=1+1'], [['header' => 'code', 'value' => '007']]),
            writerRow('phone', 'text', ['label' => ['en' => '12345678901234567890', 'fr' => 'x']], ['default' => '00221770000000']),
        ]]);
        $path = WorkbookBuilder::temporaryPath();
        (new XlsformWriter)->write($manifest, 'v1', $path);

        $rows = writtenWorkbook($manifest)['survey']['rows'];
        $sheet = (new Xlsx)->load($path)->getSheetByName('survey');

        expect($rows[0])->toMatchArray(['label::English (en)' => '0', 'label::French (fr)' => '=SUM(1,2)', 'default' => '0', 'constraint' => '=1+1', 'code' => '007'])
            ->and($rows[1])->toMatchArray(['label::English (en)' => '12345678901234567890', 'default' => '00221770000000']);

        foreach ($sheet->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $cell) {
                if ($cell->getValue() !== null) {
                    expect($cell->getDataType())->toBe(DataType::TYPE_STRING);
                }
            }
        }
    });

    it('writes a closing row as end group or end repeat with no name', function () {
        $workbook = writtenWorkbook(writerManifest(['rows' => [
            writerRow('people', 'begin repeat', ['label' => ['en' => 'People', 'fr' => 'Personnes']]),
            writerRow('details', 'begin_group'),
            writerRow('age', 'integer', ['label' => ['en' => 'Age', 'fr' => 'Âge']]),
            writerRow('__end:details', 'end_group'),
            writerRow('__end:people', 'end repeat'),
        ]]));

        expect(array_map(fn (array $row): array => [$row['type'], $row['name'] ?? null], $workbook['survey']['rows']))->toBe([
            ['begin repeat', 'people'], ['begin_group', 'details'], ['integer', 'age'], ['end group', null], ['end repeat', null],
        ]);
    });

    it('runs no query and reads no model', function () {
        DB::enableQueryLog();

        writtenWorkbook(writerManifest());

        expect(DB::getQueryLog())->toBe([]);
    });
});

describe('the choices sheet', function () {
    it('writes each list once, whichever modules use it', function () {
        prepareImports();
        $template = importedTemplate();
        supplyAttachments($template);
        $form = formOf($template);
        // A second question on the list `region`, in another module.
        DB::table('odk_survey_rows')->where('name', 'asset_name')->update(['type' => 'select_one region', 'choice_list_id' => baseList($template, 'region')->id]);

        $workbook = writtenWorkbook(buildInputsOf($form)->manifest);
        $lists = array_column($workbook['choices']['rows'], 'list_name');

        expect(writtenRows($workbook, 'survey', 'type', 'select_one region'))->toHaveCount(2)
            ->and(array_values(array_unique($lists)))->toBe(['region', 'district', 'crop_list', 'crop_use', 'income_src'])
            ->and(array_count_values($lists)['region'])->toBe(2)
            ->and($workbook['choices']['headers'])->toBe(['list_name', 'name', 'label::Language en (en)', 'label::Language fr (fr)', 'label::Language fr-SN (fr-SN)', 'region']);
    });

    it('writes choices in template order', function () {
        prepareImports();
        [$form] = buildableForm();

        $workbook = writtenWorkbook(buildInputsOf($form)->manifest);

        expect(array_column(writtenRows($workbook, 'choices', 'list_name', 'district'), 'region', 'label::Language en (en)'))->toBe([
            'Upper' => 'north', 'Central (north)' => 'north', 'Central (south)' => 'south', 'Lower' => 'south',
        ])
            ->and(array_column(writtenRows($workbook, 'choices', 'list_name', 'district'), 'name'))->toBe(['upper', 'central', 'central', 'lower']);
    });

    it('writes the owner\'s choices after the template\'s, also after a re-import', function () {
        prepareImports();
        [$form, $template] = buildableForm();
        $list = app(SetChoiceListSettings::class)->handle(asSystem(), baseList($template, 'region'), true, true);
        app(AddOwnerChoice::class)->handle(asSystem(), $form, $list, 'east', ['en' => 'East', 'fr' => 'Est', 'fr-SN' => 'Est']);
        $names = fn (): array => array_column(writtenRows(writtenWorkbook(buildInputsOf($form)->manifest), 'choices', 'list_name', 'region'), 'name');

        expect($names())->toBe(['north', 'south', 'east']);

        importWorkbook($template, workbookPath('template-v2.xlsx'));
        supplyAttachments($template);

        expect($names())->toBe(['north', 'south', 'east']);
    });

    it('leaves a hidden choice out of the workbook', function () {
        prepareImports();
        [$form, $template] = buildableForm();
        app(SetChoiceListSettings::class)->handle(asSystem(), baseList($template, 'crop_list'), true, true);
        $hidden = baseChoice($template, 'crop_list', resolvedChoices($form, 'crop_list')[0]);
        $kept = array_slice(resolvedChoices($form, 'crop_list'), 1);

        app(HideChoice::class)->handle(asSystem(), $form, $hidden);

        expect($kept)->not->toBe([])
            ->and(array_column(writtenRows(writtenWorkbook(buildInputsOf($form)->manifest), 'choices', 'list_name', 'crop_list'), 'name'))->toBe($kept);
    });

    it('leaves a list that only a file uses out of the sheet', function () {
        prepareImports();
        $template = importedTemplate();
        supplyAttachments($template, ['villages.csv' => 'income_src']);
        $form = formOf($template);
        // The only question that uses the list directly goes; the file question `village` still reads it.
        DB::table('odk_form_modules')->where('form_id', $form->id)->where('module_id', baseModule($template, 'livelihoods')->id)->update(['included' => false]);

        $inputs = buildInputsOf($form);

        expect(array_column($inputs->manifest['choice_lists'], 'list_name'))->toContain('income_src')
            ->and(array_column(writtenWorkbook($inputs->manifest)['choices']['rows'], 'list_name'))->not->toContain('income_src');
    });
});

describe('the settings sheet', function () {
    it('writes the stored Central form id and the form\'s title, never a slug of the title', function () {
        $workbook = writtenWorkbook(writerManifest([
            'form' => ['id' => 1, 'owner_id' => 1, 'template_id' => 1, 'template_revision_id' => 1, 'central_form_id' => 'existing-odk-id', 'title' => 'Renamed Survey'],
            // Whatever the template's own workbook said, the form's row decides.
            'settings' => ['form_title' => 'The template title', 'form_id' => 'renamed-survey', 'version' => '1', 'allow_choice_duplicates' => 'no'],
        ]), '20261222101502.7');

        expect($workbook['settings']['rows'])->toHaveCount(1)
            ->and($workbook['settings']['rows'][0])->toBe([
                'form_title' => 'Renamed Survey',
                'form_id' => 'existing-odk-id',
                'version' => '20261222101502.7',
                'default_language' => 'English (en)',
                'allow_choice_duplicates' => 'yes',
            ]);
    });

    it('writes the settings in the order of the design and keeps the template\'s other settings, sorted', function () {
        $workbook = writtenWorkbook(writerManifest(['settings' => [
            'style' => 'pages', 'instance_name' => '${age}', 'form_title' => 'x', 'form_id' => 'y', 'public_key' => '', 'auto_send' => 'true',
        ]]));

        expect($workbook['settings']['headers'])->toBe(['form_title', 'form_id', 'version', 'default_language', 'instance_name', 'allow_choice_duplicates', 'auto_send', 'style'])
            ->and($workbook['settings']['rows'][0])->toMatchArray(['style' => 'pages', 'auto_send' => 'true', 'instance_name' => '${age}']);
    });

    it('writes the template\'s instance_name when every question it names is in the form', function () {
        prepareImports();
        [$form] = buildableForm();

        $snapshot = snapshotOf($form);

        expect(writtenWorkbook($snapshot->build->manifest)['settings']['rows'][0]['instance_name'])->toBe('concat(${respondent_name}, " - ", ${region})')
            ->and($snapshot->warnings)->toBe([]);
    });

    it('leaves instance_name out and records the missing questions', function () {
        prepareImports();
        Log::spy();
        [$form, $template] = buildableForm();
        DB::table('odk_templates')->where('id', $template->id)->update(['settings' => json_encode([...$template->refresh()->settings, 'instance_name' => 'concat(${respondent_name}, ${gone}, ${also_gone})'])]);

        $snapshot = snapshotOf($form);

        expect(writtenWorkbook($snapshot->build->manifest)['settings']['headers'])->not->toContain('instance_name')
            ->and($snapshot->warnings)->toBe([['code' => 'instance_name_dropped', 'params' => ['questions' => ['gone', 'also_gone']]]])
            ->and($snapshot->build->manifest['warnings'])->toBe(['instance_name_dropped']);

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === ['form_id' => $form->id, 'code' => 'instance_name_dropped', 'questions' => ['gone', 'also_gone']]);
    });

    it('writes default_language only for a language of the form', function () {
        prepareImports();
        Log::spy();
        [$form, , $team] = buildableForm();
        $french = Language::query()->where('tag', 'fr')->sole();
        app(SetOwnerLanguages::class)->handle(asSystem(), $team, [$french->id]);

        $snapshot = snapshotOf($form);
        $workbook = writtenWorkbook($snapshot->build->manifest);

        expect($workbook['settings']['rows'][0]['default_language'])->toBe('Language fr (fr)')
            ->and($workbook['survey']['headers'])->toContain('label::Language fr (fr)')->not->toContain('label::Language en (en)')
            ->and($snapshot->warnings)->toBe([['code' => 'default_language_unavailable', 'params' => ['used' => 'fr']]])
            ->and(writtenWorkbook(writerManifest(['languages' => [], 'default_language' => null]))['settings']['headers'])->not->toContain('default_language');

        Log::shouldHaveReceived('warning')->once();
    });

    it('writes the same settings row every time for one build', function () {
        prepareImports();
        [$form] = buildableForm();
        $build = snapshotOf($form)->build;

        $this->travel(3)->days();
        $form->forceFill(['title' => 'Renamed since the build'])->save();

        $first = writtenWorkbook($build->manifest, $build->central_version)['settings'];
        $second = writtenWorkbook($build->fresh()->manifest, $build->central_version)['settings'];

        expect($second)->toBe($first)
            ->and($first['rows'][0]['version'])->toBe($build->central_version)
            ->and($first['rows'][0]['form_title'])->not->toBe('Renamed since the build');
    });
});
