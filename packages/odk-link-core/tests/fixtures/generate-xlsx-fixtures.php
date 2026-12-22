<?php

/*
 * Regenerates the binary XLSForm fixtures used by the tests.
 *
 *   php tests/fixtures/generate-xlsx-fixtures.php
 *
 * The .xlsx files are committed (the import logic — sheet/heading parsing — is
 * the behaviour worth testing, so we use real workbooks rather than mocking
 * maatwebsite/excel). Re-run this script whenever the fixtures need to change,
 * and commit the regenerated files alongside it.
 *
 * Regeneration is content-stable, not byte-stable: an .xlsx is a zip whose
 * entries carry the time of writing. So a workbook whose cells already hold
 * what this script would write is left untouched, and a re-run changes no file.
 *
 * Everything here is synthetic. tests/fixtures/README.md describes each file,
 * and tests/Unit/Fixtures/WorkbookFixturesTest.php checks the files against it.
 *
 * The column layout mirrors the real XLSForms in tests/assets/. The module key
 * of a survey row is the `module` column, as in those workbooks.
 */

require __DIR__ . '/../../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

const ENGLISH = 'English (en)';
const FRENCH = 'French (fr)';
const FRENCH_SENEGAL = 'French - Senegal (fr-SN)';
const TEMPLATE_LANGUAGES = [ENGLISH, FRENCH, FRENCH_SENEGAL];

/**
 * Write a workbook from an associative array of [sheetName => rows[]].
 */
function writeWorkbook(string $path, array $sheets): void
{
    if (is_file($path) && workbookCells($path) === normalisedCells($sheets)) {
        echo 'unchanged ' . $path . "\n";

        return;
    }

    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }

    $spreadsheet = new Spreadsheet;
    $spreadsheet->removeSheetByIndex(0);

    foreach ($sheets as $sheetName => $rows) {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle($sheetName);

        foreach ($rows as $r => $row) {
            foreach ($row as $c => $value) {
                $sheet->setCellValue([$c + 1, $r + 1], $value);
            }
        }
    }

    (new Xlsx($spreadsheet))->save($path);
    $spreadsheet->disconnectWorksheets();

    echo 'wrote ' . $path . "\n";
}

/**
 * The cells of an existing workbook, in the form normalisedCells() gives the intended ones.
 *
 * @return array<string, array<int, array<int, string>>>
 */
function workbookCells(string $path): array
{
    $reader = IOFactory::createReader('Xlsx');
    $reader->setReadDataOnly(true);
    $spreadsheet = $reader->load($path);
    $sheets = [];

    foreach ($spreadsheet->getSheetNames() as $sheetName) {
        $sheets[$sheetName] = $spreadsheet->getSheetByName($sheetName)->toArray(null, false, false, false);
    }

    $spreadsheet->disconnectWorksheets();

    return normalisedCells($sheets);
}

/**
 * Cells as strings, without trailing blanks, so written and read-back sheets compare equal.
 *
 * @param  array<string, array<int, array<int, mixed>>>  $sheets
 * @return array<string, array<int, array<int, string>>>
 */
function normalisedCells(array $sheets): array
{
    return array_map(fn (array $rows) => array_values(array_filter(array_map(function (array $row) {
        $cells = array_map(fn (mixed $value) => (string) ($value ?? ''), array_values($row));

        while ($cells !== [] && end($cells) === '') {
            array_pop($cells);
        }

        return $cells;
    }, $rows), fn (array $cells) => $cells !== [])), $sheets);
}

/**
 * Lay associative rows out under their headings. A translated value is a list in the order of
 * `$languages` and lands under `<key>::<language>`.
 *
 * @param  array<int, string>  $columns  column keys in order; a key in `$translated` expands to one column per language
 * @param  array<int, string>  $translated
 * @param  array<int, string>  $languages
 * @param  array<int, array<string, mixed>>  $rows
 * @return array<int, array<int, mixed>>
 */
function sheet(array $columns, array $translated, array $languages, array $rows): array
{
    $headings = [];

    foreach ($columns as $column) {
        if (! in_array($column, $translated, true)) {
            $headings[] = [$column, null];

            continue;
        }

        foreach (array_keys($languages) as $position) {
            $headings[] = [$column, $position];
        }
    }

    $table = [array_map(fn (array $heading) => $heading[1] === null ? $heading[0] : "{$heading[0]}::{$languages[$heading[1]]}", $headings)];

    foreach ($rows as $row) {
        $unknown = array_diff(array_keys($row), $columns);

        if ($unknown !== []) {
            throw new LogicException('Row uses columns the sheet does not have: ' . implode(', ', $unknown));
        }

        $table[] = array_map(fn (array $heading) => $heading[1] === null ? ($row[$heading[0]] ?? null) : ($row[$heading[0]][$heading[1]] ?? null), $headings);
    }

    return $table;
}

// ── valid-form.xlsx ─────────────────────────────────────────────────────────
// Minimal, single-language XLSForm exercising:
//  - named modules (demographics, repeats) + a row with no module (generic)
//  - a select_one referencing the `yn` choice list
//  - a begin_repeat / end_repeat (end_repeat has no name → name generated)
//  - the `required` column in true/false/1 forms

writeWorkbook(__DIR__ . '/valid-form.xlsx', [
    'survey' => [
        ['module', 'type', 'name', 'label::English (en)', 'hint::English (en)', 'required', 'relevant', 'appearance', 'calculation', 'constraint', 'choice_filter', 'repeat_count'],
        ['demographics', 'text', 'full_name', 'What is your name?', null, 'yes'],
        ['demographics', 'integer', 'age', 'How old are you?', 'In years', 'true'],
        ['demographics', 'select_one yn', 'consent', 'Do you consent?', null, '1'],
        [null, 'note', 'intro_note', 'Just a note', null, null],
        ['repeats', 'begin_repeat', 'hh_member', 'Household member', null, null, null, null, null, null, null, '3'],
        ['repeats', 'text', 'member_name', 'Member name', null, 'no'],
        ['repeats', 'end_repeat', null, null, null, null],
    ],
    'choices' => [
        ['list_name', 'name', 'label::English (en)'],
        ['yn', '1', 'Yes'],
        ['yn', '0', 'No'],
    ],
    'settings' => [
        ['form_title', 'form_id', 'version', 'default_language'],
        ['Valid Test Form', 'valid_test_form', '1', 'English (en)'],
    ],
]);

// ── multilang-form.xlsx ─────────────────────────────────────────────────────
// Same shape with a second label/hint language (Français) so translatable-
// heading detection has more than one locale to find.

writeWorkbook(__DIR__ . '/multilang-form.xlsx', [
    'survey' => [
        ['module', 'type', 'name', 'label::English (en)', 'label::Français (fr)', 'hint::English (en)', 'hint::Français (fr)', 'required'],
        ['demographics', 'text', 'full_name', 'What is your name?', 'Quel est votre nom?', null, null, 'yes'],
        ['demographics', 'select_one yn', 'consent', 'Do you consent?', 'Consentez-vous?', null, null, '1'],
    ],
    'choices' => [
        ['list_name', 'name', 'label::English (en)', 'label::Français (fr)'],
        ['yn', '1', 'Yes', 'Oui'],
        ['yn', '0', 'No', 'Non'],
    ],
    'settings' => [
        ['form_title', 'form_id', 'version', 'default_language'],
        ['Multi-language Test Form', 'multilang_test_form', '1', 'English (en)'],
    ],
]);

// ── workbooks/template-v1.xlsx and template-v2.xlsx ─────────────────────────
// One template in two revisions, for import, replacement, resolution, build and
// translation tests. Every survey row names its module, closing rows included.
//
// Revision 1 has the modules household, crops, livelihoods and closing, with:
//  - three languages, one a regional tag: labels, hints, constraint messages and
//    a translated image column
//  - a cascading select (district filtered by region; the choice `central`
//    exists once per region), and a CSV lookup filtered the same way
//  - select_one_from_file for a static CSV (villages.csv) and for an entity
//    list (farms.csv), and an image shown with a note (logo.png)
//  - a repeat with a nested repeat (crop_rep > plot_rep) and a flat repeat
//  - zeros that must survive: `default` 0, a choice named 0
//  - a column the XLSForm spec does not name (bind::odk:length)
//
// Revision 2 changes exactly this:
//  - question n_children is renamed n_under5 (same position, same labels)
//  - repeat asset_rep and its two questions are removed from livelihoods
//  - choice income_src/wage is renamed salary; choice crop_use/feed is removed
//  - module assets is added between household and crops, with list yn

/**
 * @return array<string, array<int, array<int, mixed>>>
 */
function templateWorkbook(int $revision): array
{
    $isSecond = $revision === 2;

    $household = [
        ['type' => 'begin_group', 'name' => 'hh_group', 'label' => ['Household', 'Ménage', 'Ménage'], 'appearance' => 'field-list'],
        ['type' => 'text', 'name' => 'respondent_name', 'label' => ['Name of the respondent', 'Nom du répondant', 'Nom de la personne interrogée'], 'hint' => ['As they give it', 'Tel que donné', 'Tel que donné'], 'required' => 'yes', 'bind::odk:length' => '80'],
        ['type' => 'integer', 'name' => 'hh_size', 'label' => ['How many people live here?', 'Combien de personnes vivent ici ?', 'Combien de personnes vivent dans la concession ?'], 'hint' => ['Count everyone who sleeps here', 'Comptez toutes les personnes qui dorment ici', null], 'required' => 'yes', 'constraint' => '. >= 0 and . <= 50', 'constraint_message' => ['Between 0 and 50', 'Entre 0 et 50', 'Entre 0 et 50'], 'default' => 0],
        ['type' => 'integer', 'name' => $isSecond ? 'n_under5' : 'n_children', 'label' => ['How many are under five?', 'Combien ont moins de cinq ans ?', 'Combien ont moins de cinq ans ?'], 'relevant' => '${hh_size} > 0', 'constraint' => '. <= ${hh_size}', 'constraint_message' => ['No more than the household size', 'Pas plus que la taille du ménage', 'Pas plus que la taille de la concession']],
        ['type' => 'select_one region', 'name' => 'region', 'label' => ['Region', 'Région', 'Région'], 'required' => 'yes'],
        ['type' => 'select_one district', 'name' => 'district', 'label' => ['District', 'District', 'Département'], 'required' => 'yes', 'choice_filter' => 'region=${region}'],
        ['type' => 'select_one_from_file villages.csv', 'name' => 'village', 'label' => ['Village', 'Village', 'Village'], 'choice_filter' => 'district=${district}', 'appearance' => 'minimal'],
        ['type' => 'select_one_from_file farms.csv', 'name' => 'farm', 'label' => ['Farm', 'Exploitation', 'Exploitation'], 'choice_filter' => 'village=${village}'],
        ['type' => 'geopoint', 'name' => 'location', 'label' => ['Location of the house', 'Emplacement de la maison', 'Emplacement de la maison']],
        ['type' => 'image', 'name' => 'photo', 'label' => ['Photo of the house', 'Photo de la maison', 'Photo de la maison'], 'parameters' => 'max-pixels=1024'],
        ['type' => 'end_group'],
    ];

    $assets = [
        ['type' => 'select_one yn', 'name' => 'owns_livestock', 'label' => ['Does the household own livestock?', 'Le ménage possède-t-il du bétail ?', 'La concession possède-t-elle du bétail ?'], 'required' => 'yes'],
        ['type' => 'integer', 'name' => 'livestock_count', 'label' => ['How many animals?', 'Combien d\'animaux ?', 'Combien d\'animaux ?'], 'relevant' => '${owns_livestock} = 1', 'default' => 0],
    ];

    $crops = [
        ['type' => 'begin_repeat', 'name' => 'crop_rep', 'label' => ['Crop', 'Culture', 'Culture']],
        ['type' => 'select_one crop_list', 'name' => 'crop', 'label' => ['Which crop?', 'Quelle culture ?', 'Quelle culture ?'], 'required' => 'yes'],
        ['type' => 'decimal', 'name' => 'area', 'label' => ['Area in hectares', 'Superficie en hectares', 'Superficie en hectares'], 'constraint' => '. >= 0', 'constraint_message' => ['Cannot be negative', 'Ne peut pas être négatif', 'Ne peut pas être négatif'], 'default' => 0],
        ['type' => 'select_multiple crop_use', 'name' => 'crop_uses', 'label' => ['What is it used for?', 'À quoi sert-elle ?', 'À quoi sert-elle ?']],
        ['type' => 'begin_repeat', 'name' => 'plot_rep', 'label' => ['Plot', 'Parcelle', 'Champ']],
        ['type' => 'text', 'name' => 'plot_name', 'label' => ['Name of the plot', 'Nom de la parcelle', 'Nom du champ']],
        ['type' => 'integer', 'name' => 'plot_trees', 'label' => ['Trees on the plot', 'Arbres sur la parcelle', 'Arbres dans le champ'], 'default' => 0],
        ['type' => 'end_repeat'],
        ['type' => 'end_repeat'],
    ];

    $livelihoods = [
        ['type' => 'note', 'name' => 'livelihoods_note', 'label' => ['About income', 'À propos des revenus', 'À propos des revenus'], 'media::image' => ['logo.png', 'logo.png', 'logo.png']],
        ['type' => 'select_multiple income_src', 'name' => 'income', 'label' => ['Sources of income', 'Sources de revenus', 'Sources de revenus'], 'hint' => ['Select all that apply', 'Sélectionnez tout ce qui s\'applique', 'Cochez tout ce qui s\'applique']],
        ...($isSecond ? [] : [
            ['type' => 'begin_repeat', 'name' => 'asset_rep', 'label' => ['Asset', 'Bien', 'Bien']],
            ['type' => 'text', 'name' => 'asset_name', 'label' => ['Name of the asset', 'Nom du bien', 'Nom du bien']],
            ['type' => 'integer', 'name' => 'asset_count', 'label' => ['How many?', 'Combien ?', 'Combien ?'], 'default' => 0],
            ['type' => 'end_repeat'],
        ]),
    ];

    $closing = [
        ['type' => 'calculate', 'name' => 'hh_label', 'calculation' => 'concat(${respondent_name}, " (", ${hh_size}, ")")'],
        ['type' => 'note', 'name' => 'end_note', 'label' => ['Thank you', 'Merci', 'Merci beaucoup']],
    ];

    $modules = [
        'household' => $household,
        ...($isSecond ? ['assets' => $assets] : []),
        'crops' => $crops,
        'livelihoods' => $livelihoods,
        'closing' => $closing,
    ];

    $survey = [];

    foreach ($modules as $module => $rows) {
        foreach ($rows as $row) {
            $survey[] = ['module' => $module, ...$row];
        }
    }

    $choices = [
        ['list_name' => 'region', 'name' => 'north', 'label' => ['North', 'Nord', 'Nord']],
        ['list_name' => 'region', 'name' => 'south', 'label' => ['South', 'Sud', 'Sud']],
        ['list_name' => 'district', 'name' => 'upper', 'label' => ['Upper', 'Haut', 'Haut'], 'region' => 'north'],
        ['list_name' => 'district', 'name' => 'central', 'label' => ['Central (north)', 'Centre (nord)', 'Centre (nord)'], 'region' => 'north'],
        ['list_name' => 'district', 'name' => 'central', 'label' => ['Central (south)', 'Centre (sud)', 'Centre (sud)'], 'region' => 'south'],
        ['list_name' => 'district', 'name' => 'lower', 'label' => ['Lower', 'Bas', 'Bas'], 'region' => 'south'],
        ['list_name' => 'crop_list', 'name' => 'maize', 'label' => ['Maize', 'Maïs', 'Maïs']],
        ['list_name' => 'crop_list', 'name' => 'beans', 'label' => ['Beans', 'Haricots', 'Niébé']],
        ['list_name' => 'crop_list', 'name' => 'millet', 'label' => ['Millet', 'Mil', 'Mil']],
        ['list_name' => 'crop_use', 'name' => 'food', 'label' => ['Food', 'Alimentation', 'Alimentation']],
        ['list_name' => 'crop_use', 'name' => 'sale', 'label' => ['Sale', 'Vente', 'Vente']],
        ...($isSecond ? [] : [['list_name' => 'crop_use', 'name' => 'feed', 'label' => ['Animal feed', 'Aliment pour animaux', 'Aliment de bétail']]]),
        ['list_name' => 'income_src', 'name' => 'farm', 'label' => ['Farming', 'Agriculture', 'Agriculture']],
        ['list_name' => 'income_src', 'name' => 'trade', 'label' => ['Trade', 'Commerce', 'Commerce']],
        ['list_name' => 'income_src', 'name' => $isSecond ? 'salary' : 'wage', 'label' => ['Paid work', 'Travail salarié', 'Travail salarié']],
        ...($isSecond ? [
            ['list_name' => 'yn', 'name' => 1, 'label' => ['Yes', 'Oui', 'Oui']],
            ['list_name' => 'yn', 'name' => 0, 'label' => ['No', 'Non', 'Non']],
        ] : []),
    ];

    return [
        'survey' => sheet(
            ['module', 'type', 'name', 'label', 'hint', 'required', 'relevant', 'appearance', 'calculation', 'constraint', 'constraint_message', 'choice_filter', 'repeat_count', 'default', 'media::image', 'parameters', 'bind::odk:length'],
            ['label', 'hint', 'constraint_message', 'media::image'],
            TEMPLATE_LANGUAGES,
            $survey,
        ),
        'choices' => sheet(['list_name', 'name', 'label', 'region'], ['label'], TEMPLATE_LANGUAGES, $choices),
        'settings' => [
            // ODK Central refuses a choice name that a list has twice (`district/central`, once per region)
            // unless the workbook says it is meant: recorded on a real ODK Central in C5.
            ['form_title', 'form_id', 'version', 'default_language', 'instance_name', 'allow_choice_duplicates'],
            ['Synthetic Household Survey', 'synthetic_household_survey', $isSecond ? '2026020202' : '2026010101', ENGLISH, 'concat(${respondent_name}, " - ", ${region})', 'yes'],
        ],
    ];
}

writeWorkbook(__DIR__ . '/workbooks/template-v1.xlsx', templateWorkbook(1));
writeWorkbook(__DIR__ . '/workbooks/template-v2.xlsx', templateWorkbook(2));

// ── workbooks/malformed/*.xlsx and workbooks/warnings/*.xlsx ────────────────
// Each is the same small, valid, single-language workbook with exactly one
// thing wrong, named by the file.

/**
 * @param  array<int, array<string, mixed>>  $survey
 * @param  array<int, array<string, mixed>>  $choices
 * @return array<string, array<int, array<int, mixed>>>
 */
function smallWorkbook(string $formId, array $survey, array $choices, string $language = ENGLISH): array
{
    return [
        'survey' => sheet(['module', 'type', 'name', 'label', 'required'], ['label'], [$language], $survey),
        'choices' => sheet(['list_name', 'name', 'label'], ['label'], [$language], $choices),
        'settings' => [
            ['form_title', 'form_id', 'version', 'default_language'],
            // The default language is the one the columns use, so a workbook in an unknown language has one fault.
            [str_replace('_', ' ', ucfirst($formId)), $formId, '1', $language],
        ],
    ];
}

$name = ['module' => 'people', 'type' => 'text', 'name' => 'full_name', 'label' => ['Name'], 'required' => 'yes'];
$age = ['module' => 'people', 'type' => 'integer', 'name' => 'age', 'label' => ['Age']];
$consent = ['module' => 'people', 'type' => 'select_one yn', 'name' => 'consent', 'label' => ['Consent given?']];
$yesAndNo = [
    ['list_name' => 'yn', 'name' => 1, 'label' => ['Yes']],
    ['list_name' => 'yn', 'name' => 0, 'label' => ['No']],
];

writeWorkbook(__DIR__ . '/workbooks/malformed/duplicate-question-names.xlsx', smallWorkbook('duplicate_question_names', [
    $name,
    $age,
    $consent,
    // Last, so the rows of `people` stay together: a module split in two runs is a fault of its own.
    ['module' => 'household', 'type' => 'integer', 'name' => 'age', 'label' => ['Age of the household head']],
], $yesAndNo));

writeWorkbook(__DIR__ . '/workbooks/malformed/unbalanced-group.xlsx', smallWorkbook('unbalanced_group', [
    ['module' => 'people', 'type' => 'begin_group', 'name' => 'person', 'label' => ['Person']],
    $name,
    $age,
    $consent,
], $yesAndNo));

writeWorkbook(__DIR__ . '/workbooks/malformed/unbalanced-repeat.xlsx', smallWorkbook('unbalanced_repeat', [
    $name,
    $age,
    ['module' => 'people', 'type' => 'end_repeat'],
    $consent,
], $yesAndNo));

writeWorkbook(__DIR__ . '/workbooks/malformed/missing-choice-list.xlsx', smallWorkbook('missing_choice_list', [
    $name,
    $consent,
    ['module' => 'people', 'type' => 'select_one colours', 'name' => 'favourite_colour', 'label' => ['Favourite colour']],
], $yesAndNo));

writeWorkbook(__DIR__ . '/workbooks/malformed/duplicate-choices.xlsx', smallWorkbook('duplicate_choices', [$name, $consent], [
    ...$yesAndNo,
    ['list_name' => 'yn', 'name' => 1, 'label' => ['Yes, again']],
]));

writeWorkbook(__DIR__ . '/workbooks/malformed/or-other.xlsx', smallWorkbook('or_other', [
    $name,
    [...$consent, 'type' => 'select_one yn or_other'],
], $yesAndNo));

writeWorkbook(__DIR__ . '/workbooks/malformed/unknown-language.xlsx', smallWorkbook('unknown_language', [$name, $age, $consent], $yesAndNo, 'Zzzish (zz-ZZ)'));

writeWorkbook(__DIR__ . '/workbooks/malformed/missing-module-key.xlsx', smallWorkbook('missing_module_key', [
    $name,
    [...$age, 'module' => null],
    [...$consent, 'module' => '   '],
], $yesAndNo));

writeWorkbook(__DIR__ . '/workbooks/warnings/unused-choice-list.xlsx', smallWorkbook('unused_choice_list', [$name, $consent], [
    ...$yesAndNo,
    ['list_name' => 'colours', 'name' => 'red', 'label' => ['Red']],
    ['list_name' => 'colours', 'name' => 'blue', 'label' => ['Blue']],
]));

// ── workbooks/attachments/* ─────────────────────────────────────────────────
// The files template-v1 and template-v2 expect. farms.csv is absent on purpose:
// that attachment is served by the entity list `farms`.

/** Write a non-workbook fixture only when its bytes differ, so a re-run changes no file. */
function writeFile(string $path, string $bytes): void
{
    if (is_file($path) && file_get_contents($path) === $bytes) {
        echo 'unchanged ' . $path . "\n";

        return;
    }

    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }

    file_put_contents($path, $bytes);

    echo 'wrote ' . $path . "\n";
}

writeFile(__DIR__ . '/workbooks/attachments/villages.csv', implode("\n", [
    'name,label,district',
    'v_upper_1,Synthetic Village One,upper',
    'v_upper_2,Synthetic Village Two,upper',
    'v_central_1,Synthetic Village Three,central',
    'v_lower_1,Synthetic Village Four,lower',
    '',
]));

// A one-pixel PNG.
writeFile(__DIR__ . '/workbooks/attachments/logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
