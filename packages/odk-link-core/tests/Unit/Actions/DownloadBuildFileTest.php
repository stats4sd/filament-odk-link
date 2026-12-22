<?php

/* C6 design, section 3.9: the exact file a build sent, or will send, to ODK Central. */

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Stats4sd\OdkLink\Core\Actions\DownloadBuildFile;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Forms\Build\BuildFiles;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;
use Symfony\Component\HttpFoundation\StreamedResponse;

beforeEach(fn () => prepareImports());

/** A build of a buildable form with its files stored. */
function storedBuild(): FormBuild
{
    [$form] = buildableForm();
    $snapshot = snapshotOf($form);
    app(BuildFiles::class)->store($snapshot->build, $snapshot->inputs);

    return $snapshot->build;
}

function sentBytes(StreamedResponse $response): string
{
    ob_start();
    $response->sendContent();

    return (string) ob_get_clean();
}

it('is guarded like every action', function () {
    $build = storedBuild();

    expectGuarded(fn (Actor $by) => app(DownloadBuildFile::class)->handle($by, $build), Ability::FormsDeploy, $build->form, Access::View);
    expectGuarded(fn (Actor $by) => app(DownloadBuildFile::class)->handle($by, $build, 'logo.png'), Ability::FormsDeploy, $build->form, Access::View);
});

it('streams the exact stored bytes of the workbook and of a file', function () {
    $build = storedBuild();
    $workbook = app(BuildFiles::class)->localCopy($build);

    $response = app(DownloadBuildFile::class)->handle(asSystem(), $build);
    $csv = app(DownloadBuildFile::class)->handle(asSystem(), $build, 'villages.csv');

    expect(hash('sha256', sentBytes($response)))->toBe(hash_file('sha256', $workbook))
        ->and($response->headers->get('Content-Disposition'))->toContain('attachment', "{$build->manifest['form']['central_form_id']}-1.xlsx")
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and(sentBytes($csv))->toStartWith("name,label,label_en,label_fr,label_fr-SN,region\nupper,Upper,")
        ->and(sentBytes(app(DownloadBuildFile::class)->handle(asSystem(), $build, 'logo.png')))->toBe('bytes of logo.png');

    unlink($workbook);
});

it('finds nothing for a file the build does not have, or has not stored yet', function () {
    $build = storedBuild();
    [$form] = buildableForm('template-v2.xlsx');
    $unstored = snapshotOf($form)->build;

    expect(fn () => app(DownloadBuildFile::class)->handle(asSystem(), $build, 'unknown.csv'))->toThrow(ModelNotFoundException::class)
        ->and(fn () => app(DownloadBuildFile::class)->handle(asSystem(), $unstored))->toThrow(ModelNotFoundException::class);
});

it('refuses a user of another owner before saying whether the file exists', function () {
    $build = storedBuild();
    $stranger = User::create(['name' => 'Another team\'s deployer']);
    GrantTable::install()->grant($stranger, Ability::FormsDeploy, [Access::View, Access::Change], Team::factory()->create());
    $download = app(DownloadBuildFile::class);

    expect(fn () => $download->handle(Actor::user($stranger), $build))->toThrow(AccessDenied::class)
        ->and(fn () => $download->handle(Actor::user($stranger), $build, 'unknown.csv'))->toThrow(AccessDenied::class);
});
