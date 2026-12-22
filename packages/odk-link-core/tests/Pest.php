<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Stats4sd\OdkLink\Core\Models\OdkLink\ChoiceList;
use Stats4sd\OdkLink\Core\Models\OdkLink\ChoiceListEntry;
use Stats4sd\OdkLink\Core\Models\OdkLink\XlsformLanguages\LanguageStringType;
use Stats4sd\OdkLink\Core\Models\OdkLink\XlsformLanguages\Locale;
use Stats4sd\OdkLink\Core\Models\OdkLink\XlsformModuleVersion;
use Stats4sd\OdkLink\Core\Models\OdkLink\XlsformTemplate;
use Stats4sd\OdkLink\Core\Tests\Headless\HeadlessTestCase;
use Stats4sd\OdkLink\Core\Tests\TestCase;

uses(TestCase::class)->in('Unit', 'Smoke', 'Architecture', 'ArchTest.php', 'ExampleTest.php');
uses(HeadlessTestCase::class)->in('Headless');

// One `migrate:fresh` per process on the env-driven connection (see
// RegistersTestMigrationPaths), then a transaction around each test. Tests that
// issue DDL opt out of the shared schema with the ChangesSchema trait.
uses(RefreshDatabase::class)->in('Unit', 'Smoke', 'Architecture', 'Headless', 'ArchTest.php', 'ExampleTest.php');

/**
 * Skip condition for a test that states the correct behaviour where the code has a known defect.
 * The skip message names the finding, the ledger row and the Part C milestone that restores it.
 * `ODK_SCENARIO_RUN_KNOWN_DEFECTS=1` runs these tests as they are.
 */
function knownDefect(string $finding): bool
{
    return ! getenv('ODK_SCENARIO_RUN_KNOWN_DEFECTS');
}

/** A signed-in HTTP client for a FakeOdkCentral that was installed with fake(). */
function centralApi(): PendingRequest
{
    $token = Http::post('https://central.test/v1/sessions', ['email' => 'platform@central.test', 'password' => 'synthetic'])->json('token');

    return Http::baseUrl('https://central.test/v1')->withToken($token);
}

/** The bytes of a synthetic workbook under tests/fixtures/workbooks. */
function workbookFixture(string $name): string
{
    return (string) file_get_contents(__DIR__ . "/fixtures/workbooks/{$name}");
}

/** Upload a synthetic workbook to a FakeOdkCentral as a new form, the way the Central API takes it. */
function uploadFormToCentral(int $projectId, string $workbook, bool $publish = false): Response
{
    return centralApi()
        ->withBody(workbookFixture($workbook), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->post("/projects/{$projectId}/forms?ignoreWarnings=true&publish=" . ($publish ? 'true' : 'false'));
}

/*
 * Shared fixture builders for the import/export tests.
 *
 * The form hierarchy's booted() hooks fire ODK / media side-effects on save, so
 * (as elsewhere in the suite) we insert the FK chain at the DB level and re-read
 * the models. This keeps the graph creation off the model event path.
 */

function makeXlsformTemplate(string $title = 'Test Template'): XlsformTemplate
{
    $id = DB::table('xlsform_templates')->insertGetId([
        'title' => $title,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return XlsformTemplate::find($id);
}

/**
 * Insert a module + its default version under a template. Returns the version.
 *
 * @param  array<string, mixed>  $moduleAttrs  extra columns for xlsform_modules (e.g. row_names, default_order)
 */
function addModuleVersion(XlsformTemplate $template, string $name, array $moduleAttrs = []): XlsformModuleVersion
{
    $moduleId = DB::table('xlsform_modules')->insertGetId([
        'xlsform_template_id' => $template->id,
        'name' => $name,
        'label' => $name,
        'created_at' => now(),
        'updated_at' => now(),
        ...$moduleAttrs,
    ]);

    $versionId = DB::table('xlsform_module_versions')->insertGetId([
        'xlsform_module_id' => $moduleId,
        'name' => 'Global ' . $name,
        'is_default' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return XlsformModuleVersion::find($versionId);
}

function addChoiceList(XlsformModuleVersion $version, string $listName, array $attrs = []): ChoiceList
{
    $id = DB::table('choice_lists')->insertGetId([
        'xlsform_module_version_id' => $version->id,
        'list_name' => $listName,
        'created_at' => now(),
        'updated_at' => now(),
        ...$attrs,
    ]);

    return ChoiceList::find($id);
}

function addChoiceListEntry(ChoiceList $choiceList, string $name, array $attrs = []): ChoiceListEntry
{
    $id = DB::table('choice_list_entries')->insertGetId([
        'choice_list_id' => $choiceList->id,
        'name' => $name,
        'properties' => json_encode([]),
        'created_at' => now(),
        'updated_at' => now(),
        ...$attrs,
    ]);

    return ChoiceListEntry::find($id);
}

function makeLocale(string $isoAlpha2 = 'en'): Locale
{
    $languageId = DB::table('languages')->insertGetId([
        'iso_alpha2' => $isoAlpha2,
        'name' => $isoAlpha2,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $localeId = DB::table('locales')->insertGetId([
        'language_id' => $languageId,
        'is_default' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return Locale::find($localeId);
}

function makeLanguageStringType(string $name = 'label'): LanguageStringType
{
    $id = DB::table('language_string_types')->insertGetId([
        'name' => $name,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return LanguageStringType::find($id);
}
