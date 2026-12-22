<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Stats4sd\OdkLink\Core\Tests\Headless\HeadlessTestCase;
use Stats4sd\OdkLink\Core\Tests\TestCase;

require_once __DIR__ . '/Support/GuardedActionExpectations.php';
require_once __DIR__ . '/Support/OperationHelpers.php';
require_once __DIR__ . '/Support/WorkbookHelpers.php';
require_once __DIR__ . '/Support/ImportHelpers.php';
require_once __DIR__ . '/Support/TwoConnections.php';
require_once __DIR__ . '/Support/FormHelpers.php';
require_once __DIR__ . '/Support/SourceFiles.php';
require_once __DIR__ . '/Support/AccessHelpers.php';
require_once __DIR__ . '/Support/BuildHelpers.php';
require_once __DIR__ . '/Support/DeployHelpers.php';

uses(TestCase::class)->in('Unit', 'Smoke', 'Schema', 'Architecture', 'Performance', 'ArchTest.php', 'ExampleTest.php');
uses(HeadlessTestCase::class)->in('Headless');

// One `migrate:fresh` per process on the env-driven connection (see
// RegistersTestMigrationPaths), then a transaction around each test. Tests that
// issue DDL opt out of the shared schema with the ChangesSchema trait.
uses(RefreshDatabase::class)->in('Unit', 'Smoke', 'Schema', 'Architecture', 'Performance', 'Headless', 'ArchTest.php', 'ExampleTest.php');

/**
 * The one skip message for an expectation whose subject is not there yet. It names the finding or
 * ledger ids and the Part C milestone (or C2a stage) that restores the test, so the restore list of a
 * milestone is `grep -rn "restoreIn('C9'" tests`.
 */
function restoreIn(string $milestone, string $ids, string $what): string
{
    return "{$ids} – restore in {$milestone}: {$what}";
}

/** The 27 package table names, in migration order. */
function odkTables(): array
{
    return [
        'odk_languages', 'odk_templates', 'odk_template_revisions', 'odk_modules', 'odk_module_variants', 'odk_choice_lists',
        'odk_choices', 'odk_hidden_choices', 'odk_entity_lists', 'odk_template_attachments', 'odk_survey_rows',
        'odk_owner_languages', 'odk_texts', 'odk_forms', 'odk_form_modules', 'odk_form_builds', 'odk_projects',
        'odk_app_users', 'odk_app_user_forms', 'odk_operations', 'odk_submissions', 'odk_submission_attachments',
        'odk_data_tables', 'odk_data_mappings', 'odk_variables', 'odk_records', 'odk_entities',
    ];
}

/** Every table on the test connection whose name starts with `odk_`, sorted. */
function existingOdkTables(): array
{
    return collect(Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false))
        ->filter(fn (string $table) => str_starts_with($table, 'odk_'))
        ->sort()
        ->values()
        ->all();
}

/** Rolls back the package migrations only, leaving the host tables (teams, users, media) in place. */
function rollBackPackageMigrations(): void
{
    Artisan::call('migrate:rollback', ['--path' => dirname(__DIR__) . '/database/migrations', '--realpath' => true]);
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
