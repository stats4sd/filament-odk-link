<?php

use Stats4sd\OdkLink\Core\Imports\Workbook\IssueBag;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueSeverity;
use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedWorkbook;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookIssue;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookParser;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookReader;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookValidator;

/** The languages the workbook tests treat as installed. No table is read: the parser is given the tags. */
const WORKBOOK_TEST_LANGUAGES = ['en', 'fr', 'fr-SN', 'es'];

/** The path of a committed workbook: a name under tests/fixtures/workbooks, or `fixtures:` / `assets:` for the other two folders. */
function workbookPath(string $name): string
{
    return match (true) {
        str_starts_with($name, 'assets:') => dirname(__DIR__) . '/assets/' . substr($name, 7),
        str_starts_with($name, 'fixtures:') => dirname(__DIR__) . '/fixtures/' . substr($name, 9),
        default => dirname(__DIR__) . "/fixtures/workbooks/{$name}",
    };
}

/** @param  list<string>  $installedTags */
function parseWorkbook(string $path, array $installedTags = WORKBOOK_TEST_LANGUAGES): ParsedWorkbook
{
    return (new WorkbookParser)->parse((new WorkbookReader)->read($path), $installedTags);
}

/**
 * Everything the local checks say about a workbook: reader, parser and validator.
 *
 * @param  list<string>  $installedTags
 */
function workbookIssues(string $path, array $installedTags = WORKBOOK_TEST_LANGUAGES): IssueBag
{
    $workbook = parseWorkbook($path, $installedTags);

    return (new IssueBag)->merge($workbook->issues)->merge((new WorkbookValidator)->validate($workbook));
}

/**
 * The error codes of a workbook, sorted, without repeats.
 *
 * @param  list<string>  $installedTags
 * @return list<string>
 */
function workbookErrorCodes(string $path, array $installedTags = WORKBOOK_TEST_LANGUAGES): array
{
    return workbookIssues($path, $installedTags)->codes(IssueSeverity::Error);
}

/** The one issue of a code. Fails when there is none or more than one. */
function workbookIssue(IssueBag $issues, string $code): WorkbookIssue
{
    $found = array_values(array_filter($issues->all(), fn (WorkbookIssue $issue): bool => $issue->code === $code));

    expect($found)->toHaveCount(1, "Expected exactly one [{$code}] issue.");

    return $found[0];
}
