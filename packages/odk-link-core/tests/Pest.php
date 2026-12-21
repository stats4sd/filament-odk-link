<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Stats4sd\OdkLink\Core\Tests\Headless\HeadlessTestCase;
use Stats4sd\OdkLink\Core\Tests\TestCase;

uses(TestCase::class)->in('Unit', 'Smoke', 'Architecture', 'ArchTest.php', 'ExampleTest.php');
uses(HeadlessTestCase::class)->in('Headless');

// One `migrate:fresh` per process on the env-driven connection (see
// RegistersTestMigrationPaths), then a transaction around each test. Tests that
// issue DDL opt out of the shared schema with the ChangesSchema trait.
uses(RefreshDatabase::class)->in('Unit', 'Smoke', 'Architecture', 'Headless', 'ArchTest.php', 'ExampleTest.php');

/**
 * The one skip message for an expectation whose subject is not there yet. It names the finding or
 * ledger ids and the Part C milestone (or C2a stage) that restores the test, so the restore list of a
 * milestone is `grep -rn "restoreIn('C9'" tests`.
 */
function restoreIn(string $milestone, string $ids, string $what): string
{
    return "{$ids} – restore in {$milestone}: {$what}";
}

/**
 * Skip message for a test the C2 transition inventory marks for deletion with its subject. The test
 * stays in place until its removal is approved: `grep -rn "retireWithApproval(" tests`.
 */
function retireWithApproval(string $ids, string $why): string
{
    return "{$ids} – retire with approval: {$why}";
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
