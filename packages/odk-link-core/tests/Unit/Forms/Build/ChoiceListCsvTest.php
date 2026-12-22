<?php

/*
 * C6 design, section 3.4: a choice-list attachment is a CSV written from the list as the form has it, or
 * from the table a host's `ChoiceListCsvProvider` returns. The package is the only writer of the bytes.
 *
 * - L05: a hidden choice is absent from the CSV and an owner's choice is in it, as in the workbook.
 */

use Stats4sd\OdkLink\Core\Actions\AddOwnerChoice;
use Stats4sd\OdkLink\Core\Actions\HideChoice;
use Stats4sd\OdkLink\Core\Actions\SetChoiceListSettings;
use Stats4sd\OdkLink\Core\Contracts\ChoiceListCsv;
use Stats4sd\OdkLink\Core\Contracts\ChoiceListCsvProvider;
use Stats4sd\OdkLink\Core\Forms\Build\AttachmentCollector;
use Stats4sd\OdkLink\Core\Forms\Build\BuildAttachment;
use Stats4sd\OdkLink\Core\Forms\Build\ChoiceListCsvWriter;
use Stats4sd\OdkLink\Core\Forms\Build\DefaultChoiceListCsv;
use Stats4sd\OdkLink\Core\Forms\ProblemCode;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Tests\Support\FixedChoiceListCsv;

beforeEach(fn () => prepareImports());

/** The CSV attachment a build of the form would carry under that name. */
function csvAttachment(Form $form, string $name = 'villages.csv'): BuildAttachment
{
    return collect(buildInputsOf($form)->attachments)->firstWhere('name', $name);
}

it('writes name, the default language\'s label, a label per language and the list\'s other columns', function () {
    [$form] = buildableForm();

    $csv = csvAttachment($form);

    expect($csv->contents)->toBe(implode("\n", [
        'name,label,label_en,label_fr,label_fr-SN,region',
        'upper,Upper,Upper,Haut,Haut,north',
        'central,Central (north),Central (north),Centre (nord),Centre (nord),north',
        'central,Central (south),Central (south),Centre (sud),Centre (sud),south',
        'lower,Lower,Lower,Bas,Bas,south',
        '',
    ]))
        ->and($csv->listName)->toBe('district')
        ->and($csv->sha256)->toBe(hash('sha256', $csv->contents))
        ->and($csv->md5)->toBe(md5($csv->contents))
        ->and($csv->bytes)->toBe(strlen($csv->contents))
        ->and(app(ChoiceListCsvProvider::class))->toBeInstanceOf(DefaultChoiceListCsv::class);
});

it('leaves a hidden choice out of the choice-list CSV and adds the owner\'s', function () {
    [$form, $template] = buildableForm();
    $other = formOf($template);
    $list = app(SetChoiceListSettings::class)->handle(asSystem(), baseList($template, 'district'), true, true);
    app(HideChoice::class)->handle(asSystem(), $form, baseChoice($template, 'district', 'lower'));
    app(AddOwnerChoice::class)->handle(asSystem(), $form, $list, 'coast', ['en' => 'Coast', 'fr' => 'Côte', 'fr-SN' => 'Côte'], extra: ['region' => 'south']);

    $names = fn (Form $of): array => array_map(fn (string $line): string => explode(',', $line)[0], array_slice(explode("\n", trim((string) csvAttachment($of)->contents)), 1));

    expect($names($form))->toBe(['upper', 'central', 'central', 'coast'])
        ->and(csvAttachment($form)->contents)->toContain('coast,Coast,Coast,Côte,Côte,south')
        ->and($names($other))->toBe(['upper', 'central', 'central', 'lower']);
});

it('quotes a field only when it needs it, and writes UTF-8 with no byte-order mark and line feeds alone', function () {
    $bytes = (new ChoiceListCsvWriter)->bytes(new ChoiceListCsv(
        ['name', 'label', 'note'],
        [
            ['a', 'Saint-Louis, Sénégal', 'plain'],
            ['b', 'He said "yes"', "two\nlines"],
            ['0', ' padded ', ''],
            ['d', 'Ñandú 日本', '007'],
        ],
    ));

    expect($bytes)->toBe("name,label,note\na,\"Saint-Louis, Sénégal\",plain\nb,\"He said \"\"yes\"\"\",\"two\nlines\"\n0,\" padded \",\nd,Ñandú 日本,007\n")
        ->and(str_starts_with($bytes, "\xEF\xBB\xBF"))->toBeFalse()
        ->and($bytes)->not->toContain("\r")
        ->and(mb_check_encoding($bytes, 'UTF-8'))->toBeTrue();
});

it('uses and hashes the table a host provider returns', function () {
    [$form, $template, $team] = buildableForm();
    $provider = FixedChoiceListCsv::install(new ChoiceListCsv(['name', 'label', 'district'], [['v1', 'Village one', 'upper']]));

    $csv = csvAttachment($form);
    $request = $provider->requests[0];

    expect($csv->contents)->toBe("name,label,district\nv1,Village one,upper\n")
        ->and($csv->sha256)->toBe(hash('sha256', "name,label,district\nv1,Village one,upper\n"))
        ->and([$request->formId, $request->ownerId, $request->templateId, $request->attachmentName, $request->list->listName])->toBe([$form->id, $team->id, $template->id, 'villages.csv', 'district'])
        ->and(array_map(fn ($language) => $language->tag, $request->languages))->toBe(['en', 'fr', 'fr-SN'])
        ->and($request->defaultLanguage?->tag)->toBe('en');
});

it('falls back to the package\'s table when the host provider returns null', function () {
    [$form] = buildableForm();
    $default = csvAttachment($form)->contents;

    $provider = FixedChoiceListCsv::install(null);

    expect(csvAttachment($form)->contents)->toBe($default)
        ->and($provider->requests)->toHaveCount(1);
});

it('refuses a table that cannot be written as a CSV', function (ChoiceListCsv $table) {
    [$form] = buildableForm();
    FixedChoiceListCsv::install($table);

    [$attachments, $problems] = app(AttachmentCollector::class)->collect(resolveForm($form));

    expect(array_column($attachments, 'name'))->toBe(['farms.csv', 'logo.png'])
        ->and($problems)->toHaveCount(1)
        ->and($problems[0]->code)->toBe(ProblemCode::ChoiceListCsvInvalid)
        ->and($problems[0]->isBlocking())->toBeTrue()
        ->and($problems[0]->params)->toBe(['name' => 'villages.csv'])
        ->and($problems[0]->message())->toContain('villages.csv');
})->with([
    'no name heading' => [new ChoiceListCsv(['code', 'label'], [['a', 'A']])],
    'a blank heading' => [new ChoiceListCsv(['name', ' '], [['a', 'A']])],
    'a repeated heading' => [new ChoiceListCsv(['name', 'label', 'label'], [['a', 'A', 'A']])],
    'a row of another width' => [new ChoiceListCsv(['name', 'label'], [['a', 'A'], ['b']])],
    'a cell that is not text' => [new ChoiceListCsv(['name', 'label'], [['a', 7]])],
    'a heading that is not text' => [new ChoiceListCsv(['name', 3], [['a', 'A']])],
]);
