<?php

/*
 * L85, L95: the path of a row is the chain of groups and repeats around it, and a repeat's own path is
 * ODK Central's field path. The restored cases of the old PrepareSurveyRowPathsTest, with one change: the
 * path inside a repeat keeps the repeats around it instead of starting again.
 */

use Stats4sd\OdkLink\Core\Imports\Workbook\ParsedRepeat;
use Stats4sd\OdkLink\Core\Tests\Support\Central\UploadedXlsform;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

/** @return array<string, string>  Row name => path, in workbook order. */
function pathsOf(string $path): array
{
    $paths = [];

    foreach (parseWorkbook($path)->surveyRows() as [, $row]) {
        $paths[$row->name] = $row->path;
    }

    return $paths;
}

function groupThenRepeatWorkbook(): string
{
    $row = fn (string $type, ?string $name) => ['module' => 'mod', 'type' => $type, 'name' => $name, 'label::English (en)' => 'Label'];

    return WorkbookBuilder::small()
        ->survey([$row('begin_group', 'g1'), $row('text', 'q1'), $row('end_group', 'eg'), $row('begin_repeat', 'r1'), $row('text', 'q2'), $row('end_repeat', 'er')])
        ->path();
}

it('nests the rows of a group under the group and unwinds at its end', function () {
    $paths = pathsOf(groupThenRepeatWorkbook());

    expect($paths['g1'])->toBe('')
        ->and($paths['q1'])->toBe('/g1')
        ->and($paths['__end:g1'])->toBe('');
});

it('keeps the enclosing repeat in the path of a row inside it', function () {
    $path = groupThenRepeatWorkbook();
    $paths = pathsOf($path);

    expect($paths['r1'])->toBe('')
        ->and($paths['q2'])->toBe('/r1')
        ->and(array_map(fn (ParsedRepeat $repeat) => [$repeat->path, $repeat->name, $repeat->moduleKey, $repeat->label], parseWorkbook($path)->repeats))
        ->toBe([['/r1', 'r1', 'mod', 'Label']]);
});

it('gives the closing row of a repeat the path of its opener, and nothing after it', function () {
    $row = fn (string $type, ?string $name) => ['module' => 'mod', 'type' => $type, 'name' => $name];
    $path = WorkbookBuilder::small()
        ->survey([$row('begin_repeat', 'r1'), $row('text', 'q2'), $row('end_repeat', null), $row('text', 'after')])
        ->path();

    expect(pathsOf($path))->toBe(['r1' => '', 'q2' => '/r1', '__end:r1' => '', 'after' => '']);
});

it('gives every row of the template fixture the path of its groups and repeats', function () {
    $paths = pathsOf(workbookPath('template-v1.xlsx'));

    expect(array_filter($paths, fn (string $path) => $path !== ''))->toBe([
        'respondent_name' => '/hh_group', 'hh_size' => '/hh_group', 'n_children' => '/hh_group', 'region' => '/hh_group', 'district' => '/hh_group',
        'village' => '/hh_group', 'farm' => '/hh_group', 'location' => '/hh_group', 'photo' => '/hh_group',
        'crop' => '/crop_rep', 'area' => '/crop_rep', 'crop_uses' => '/crop_rep', 'plot_rep' => '/crop_rep',
        'plot_name' => '/crop_rep/plot_rep', 'plot_trees' => '/crop_rep/plot_rep', '__end:plot_rep' => '/crop_rep',
        'asset_name' => '/asset_rep', 'asset_count' => '/asset_rep',
    ])
        ->and($paths['hh_group'])->toBe('')
        ->and($paths['__end:crop_rep'])->toBe('')
        ->and($paths['end_note'])->toBe('');
});

it('lists the repeats outermost first, each by the field path ODK Central gives it', function () {
    $workbook = parseWorkbook(workbookPath('template-v1.xlsx'));
    $centralPaths = array_column(UploadedXlsform::fromBytes(workbookFixture('template-v1.xlsx'))->fields, 'type', 'path');

    expect(array_map(fn (ParsedRepeat $repeat) => [$repeat->path, $repeat->name, $repeat->moduleKey, $repeat->label], $workbook->repeats))->toBe([
        ['/crop_rep', 'crop_rep', 'crops', 'Crop'],
        ['/crop_rep/plot_rep', 'plot_rep', 'crops', 'Plot'],
        ['/asset_rep', 'asset_rep', 'livelihoods', 'Asset'],
    ]);

    foreach ($workbook->repeats as $repeat) {
        expect($centralPaths[$repeat->path] ?? null)->toBe('repeat');
    }
});

it('puts a repeat inside a group under the group', function () {
    $row = fn (string $type, ?string $name) => ['module' => 'mod', 'type' => $type, 'name' => $name];
    $path = WorkbookBuilder::small()
        ->survey([$row('begin_group', 'hh_group'), $row('begin_repeat', 'members'), $row('text', 'member_name'), $row('end_repeat', null), $row('end_group', null)])
        ->path();

    expect(parseWorkbook($path)->repeats[0]->path)->toBe('/hh_group/members')
        ->and(pathsOf($path)['member_name'])->toBe('/hh_group/members');
});

it('refuses a path longer than the column that stores it', function () {
    $row = fn (string $type, ?string $name) => ['module' => 'mod', 'type' => $type, 'name' => $name];
    $names = [str_repeat('a', 200), str_repeat('b', 200), str_repeat('c', 200)];
    $path = WorkbookBuilder::small()
        ->survey([
            $row('begin_group', $names[0]), $row('begin_group', $names[1]), $row('begin_group', $names[2]),
            $row('end_group', null), $row('end_group', null), $row('end_group', null),
        ])
        ->path();

    $issue = workbookIssue(workbookIssues($path), 'value_too_long');

    expect($issue->params['what'])->toBe('path')
        ->and($issue->params['limit'])->toBe(500)
        ->and($issue->row)->toBe(4);
});
