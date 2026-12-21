<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Stats4sd\OdkLink\Filament\Tests\PanelTestCase;
use Stats4sd\OdkLink\Filament\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->in('Unit', 'Smoke', 'ArchTest.php');
uses(PanelTestCase::class, RefreshDatabase::class)->in('Feature');

/**
 * The one skip message for an expectation whose subject is not there yet. It names the finding or
 * ledger ids and the Part C milestone (or C2a stage) that restores the test, so the restore list of a
 * milestone is `grep -rn "restoreIn('7a'" tests`.
 */
function restoreIn(string $milestone, string $ids, string $what): string
{
    return "{$ids} – restore in {$milestone}: {$what}";
}
