<?php

/*
 * C6, end to end (design 13.4): two teams deploy and publish their forms of one template, change them, undo
 * changes, take a replaced file, a second revision and a new mapping, and one deploy dies half-way. Every
 * step asserts what the fake ODK Central holds: the versions it has published, the draft it has and who may
 * reach the form. Nothing one team does reaches the other's project.
 */

use Illuminate\Support\Facades\Event;
use Stats4sd\OdkLink\Core\Actions\AddOwnerChoice;
use Stats4sd\OdkLink\Core\Actions\DeleteOwnerChoice;
use Stats4sd\OdkLink\Core\Actions\HideChoice;
use Stats4sd\OdkLink\Core\Actions\SetChoiceListSettings;
use Stats4sd\OdkLink\Core\Actions\SetDataMapping;
use Stats4sd\OdkLink\Core\Enums\AppUserScope;
use Stats4sd\OdkLink\Core\Events\FormPublished;
use Stats4sd\OdkLink\Core\Forms\Build\BuildFiles;
use Stats4sd\OdkLink\Core\Forms\DraftState;
use Stats4sd\OdkLink\Core\Forms\FormState;
use Stats4sd\OdkLink\Core\Forms\FormStatus;
use Stats4sd\OdkLink\Core\Forms\LiveState;
use Stats4sd\OdkLink\Core\Imports\Template\Canonical;
use Stats4sd\OdkLink\Core\Models\DataTable;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Support\MarkFormsStale;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Support\Central\WorkerKilled;
use Stats4sd\OdkLink\Core\Tests\Support\FakeOdkCentral;

beforeEach(function () {
    prepareImports();
    $this->central = (new FakeOdkCentral)->fake();
});

/** The stored bytes of one attachment of a build. */
function buildAttachment(FormBuild $build, string $name): string
{
    $path = app(BuildFiles::class)->localCopy($build, $name);

    try {
        return (string) file_get_contents($path);
    } finally {
        unlink($path);
    }
}

it('deploys and publishes two teams\' forms through changes, undone changes, a new revision, a new mapping and a killed worker', function () {
    $central = $this->central;
    $published = [];
    Event::listen(FormPublished::class, function (FormPublished $event) use (&$published) {
        $published[] = $event->formId;
    });

    [$formA, $template, $teamA] = buildableForm();
    $teamB = Team::factory()->create();
    $formB = formOf($template, $teamB);
    clearStale($formB);
    app(SetChoiceListSettings::class)->handle(asSystem(), baseList($template, 'district'), true, true);
    app(HideChoice::class)->handle(asSystem(), $formA, baseChoice($template, 'district', 'lower'));

    $projectA = projectOnCentral($teamA);
    $projectB = projectOnCentral($teamB);
    $sharedA = finishedAppUser($projectA, 'Shared access', AppUserScope::Owner);
    $sharedB = finishedAppUser($projectB, 'Shared access', AppUserScope::Owner);
    $enumeratorA = finishedAppUser($projectA, 'Named Enumerator');
    wantAccess($enumeratorA, $formA);

    $versions = fn (Form $form): array => versionsOnCentral($central, $form);
    $draft = fn (Form $form): ?array => draftOnCentral($central, $form);
    $state = fn (Form $form): FormState => FormState::of($form->refresh());
    $assigned = fn (Form $form): array => $central->assignedAppUsers(centralProjectOf($form), $form->central_form_id);

    // 1. Both deploy.
    expectSucceeded(deploy($formA));
    expectSucceeded(deploy($formB));
    $a1 = draftBuildOf($formA);
    $b1 = draftBuildOf($formB);

    expect($projectA->central_project_id)->not->toBe($projectB->central_project_id)
        ->and($draft($formA)['version'])->toBe($a1->central_version)
        ->and($draft($formB)['version'])->toBe($b1->central_version)
        ->and($draft($formA)['attachments']['logo.png'])->toBe(md5('bytes of logo.png'))->toBe($draft($formB)['attachments']['logo.png'])
        ->and($draft($formA)['attachments']['villages.csv'])->toBe(md5(buildAttachment($a1, 'villages.csv')))
        ->and($draft($formB)['attachments']['villages.csv'])->toBe(md5(buildAttachment($b1, 'villages.csv')))
        ->and(buildAttachment($a1, 'villages.csv'))->not->toContain('lower')
        ->and(buildAttachment($b1, 'villages.csv'))->toContain('lower')
        ->and([$versions($formA), $versions($formB)])->toBe([[], []])
        ->and([$state($formA)->status(), $state($formB)->status()])->toBe([FormStatus::DraftReady, FormStatus::DraftReady]);

    // 2. Both publish.
    expectSucceeded(publish($formA));
    expectSucceeded(publish($formB));

    expect([$versions($formA), $versions($formB)])->toBe([[$a1->central_version], [$b1->central_version]])
        ->and($assigned($formA))->toBe([$sharedA->central_id, $enumeratorA->central_id])
        ->and($assigned($formB))->toBe([$sharedB->central_id])
        ->and($central->projectRolesOf((int) $projectA->central_project_id, $enumeratorA->central_id))->toBe([])
        ->and($draft($formA)['version'])->toBe($a1->central_version)
        ->and($draft($formB)['version'])->toBe($b1->central_version)
        ->and([$state($formA)->status(), $state($formB)->status()])->toBe([FormStatus::Published, FormStatus::Published])
        ->and($published)->toBe([$formA->id, $formB->id]);

    // 3. B publishes again: no new version, no event.
    $again = centralRequestsDuring($central, fn () => expectSucceeded(publish($formB)));

    expect(centralWrites($again))->toBe([])
        ->and($versions($formB))->toBe([$b1->central_version])
        ->and($published)->toBe([$formA->id, $formB->id]);

    // 4. A adds a choice and renames a label; only A's form is out of date (F35).
    $added = app(AddOwnerChoice::class)->handle(asSystem(), $formA->refresh(), baseList($template, 'district'), 'riverside', ['en' => 'Riverside', 'fr' => 'Rive', 'fr-SN' => 'Rive'], 'north');
    setOwnerText($formA->refresh(), baseRow($template, 'region'), 'fr', 'Zone');

    expect([$state($formA)->status(), $state($formB)->status()])->toBe([FormStatus::DraftOutOfDate, FormStatus::Published]);

    expectSucceeded(deploy($formA));
    $a2 = draftBuildOf($formA);

    expect($a2->number)->toBe(2)
        ->and($draft($formA)['version'])->toBe($a2->central_version)
        ->and($versions($formA))->toBe([$a1->central_version])
        ->and($state($formA)->live)->toBe(LiveState::Behind)
        ->and(buildAttachment($a2, 'villages.csv'))->toContain('riverside');

    expectSucceeded(publish($formA));

    expect($versions($formA))->toBe([$a1->central_version, $a2->central_version])
        ->and($formA->refresh()->published_build_id)->toBe($a2->id)
        ->and($state($formA)->live)->toBe(LiveState::Current);

    // 5. A undoes the change. What is live is build 2, so the content of build 1 becomes a third build with a
    // third version: an old version is never published again.
    app(DeleteOwnerChoice::class)->handle(asSystem(), $formA->refresh(), $added);
    setOwnerText($formA->refresh(), baseRow($template, 'region'), 'fr', null);
    expectSucceeded(deploy($formA));
    $a3 = draftBuildOf($formA);

    expect($a3->number)->toBe(3)
        ->and($a3->input_hash)->toBe($a1->input_hash)
        ->and($a3->central_version)->not->toBe($a1->central_version);

    expectSucceeded(publish($formA));

    expect($versions($formA))->toBe([$a1->central_version, $a2->central_version, $a3->central_version]);

    // A edits, deploys, undoes the edit and deploys again: the published build is the draft again, restored
    // from what is live, and a publish makes no version.
    setOwnerText($formA->refresh(), baseRow($template, 'region'), 'fr', 'Zone');
    expectSucceeded(deploy($formA));
    $a4 = draftBuildOf($formA);
    setOwnerText($formA->refresh(), baseRow($template, 'region'), 'fr', null);
    $undone = centralRequestsDuring($central, fn () => expectSucceeded(deploy($formA)));

    expect($a4->number)->toBe(4)
        ->and($formA->refresh()->draft_build_id)->toBe($a3->id)
        ->and($draft($formA)['version'])->toBe($a3->central_version)
        ->and(array_values(array_filter(centralWrites($undone), fn (string $request): bool => ! str_contains($request, '/attachments/'))))
        ->toBe(['POST /projects/' . centralProjectOf($formA) . "/forms/{$formA->central_form_id}/draft"]);

    expectSucceeded(publish($formA));

    expect($versions($formA))->toHaveCount(3)
        ->and(FormBuild::query()->where('form_id', $formA->id)->count())->toBe(4)
        ->and($published)->toBe([$formA->id, $formB->id, $formA->id, $formA->id]);

    // 6. An administrator replaces logo.png: both forms are marked, and each deploy sends the logo and nothing else.
    supplyFile($template, 'logo.png', 'a newer synthetic logo');

    expect(array_values(staleReasons($formA, $formB)))->toBe([MarkFormsStale::ATTACHMENT, MarkFormsStale::ATTACHMENT]);

    foreach ([$formA, $formB] as $form) {
        $sent = centralRequestsDuring($central, fn () => expectSucceeded(deploy($form)));
        $route = '/projects/' . centralProjectOf($form) . "/forms/{$form->central_form_id}/draft";

        expect(centralWrites($sent))->toBe(["POST {$route}", "POST {$route}/attachments/logo.png"])
            ->and($draft($form)['attachments']['logo.png'])->toBe(md5('a newer synthetic logo'));
    }

    // 7. The second revision is imported. The import touches no owner's project (L35), and the next deploy
    // of each owner contains the module the template gained (L61).
    $import = centralRequestsDuring($central, fn () => expectSucceeded(importWorkbook($template, workbookPath('template-v2.xlsx'))));
    supplyAttachments($template);

    expect(array_filter($import, fn (string $request): bool => str_contains($request, "/projects/{$projectA->central_project_id}/") || str_contains($request, "/projects/{$projectB->central_project_id}/")))->toBe([])
        ->and([$state($formA)->draft, $state($formB)->draft])->toBe([DraftState::OutOfDate, DraftState::OutOfDate]);

    expectSucceeded(deploy($formA));
    expectSucceeded(deploy($formB));

    expect(array_column(draftBuildOf($formA)->manifest['modules'], 'key'))->toBe(['household', 'assets', 'crops', 'livelihoods', 'closing'])
        ->and(array_column(draftBuildOf($formB)->manifest['modules'], 'key'))->toBe(['household', 'assets', 'crops', 'livelihoods', 'closing'])
        ->and($draft($formB)['version'])->toBe(draftBuildOf($formB)->central_version)
        ->and($versions($formB))->toBe([$b1->central_version]);

    // 8. An administrator maps a repeat of the template to another table: both forms are marked, and B's
    // publish is a new version of the same workbook. The earlier builds keep their mapping (M1, L90).
    expectSucceeded(publish($formB));
    $beforeMapping = publishedBuildOf($formB);
    $frozen = $beforeMapping->mapping;
    app(SetDataMapping::class)->handle(asSystem(), $template, '/crop_rep', DataTable::factory()->create());

    expect(array_values(staleReasons($formA, $formB)))->toBe([MarkFormsStale::DATA_MAPPING, MarkFormsStale::DATA_MAPPING]);

    expectSucceeded(publish($formB));
    $afterMapping = publishedBuildOf($formB);

    expect($afterMapping->id)->not->toBe($beforeMapping->id)
        ->and($versions($formB))->toBe([$b1->central_version, $beforeMapping->central_version, $afterMapping->central_version])
        ->and(Canonical::same($afterMapping->manifest, $beforeMapping->manifest))->toBeTrue()
        ->and($afterMapping->input_hash)->toBe($beforeMapping->input_hash)
        ->and($afterMapping->mapping_hash)->not->toBe($beforeMapping->mapping_hash)
        ->and(Canonical::same($beforeMapping->refresh()->mapping, $frozen))->toBeTrue()
        ->and(Canonical::same($afterMapping->mapping, $frozen))->toBeFalse();

    // 9. A's deploy is killed after the draft was replaced: the next one sends no workbook and completes,
    // and the first run keeps its own cause (L64).
    $routeA = '/projects/' . centralProjectOf($formA) . "/forms/{$formA->central_form_id}/draft";
    $central->dieAfter('POST', $routeA);

    $killed = deploy($formA);
    $resumed = centralRequestsDuring($central, function () use (&$second, $formA) {
        $second = deploy($formA);
    });

    expect($killed->status)->toBe(OperationStatus::Failed)
        ->and($killed->errors[0]['exception_class'])->toBe(WorkerKilled::class)
        ->and($second->status)->toBe(OperationStatus::Succeeded)
        ->and($killed->refresh()->errors)->toHaveCount(1)
        ->and($resumed)->not->toContain("POST {$routeA}")
        ->and($draft($formA)['version'])->toBe(draftBuildOf($formA)->central_version)
        ->and($state($formA)->draft)->toBe(DraftState::Current)
        ->and($versions($formA))->toHaveCount(3);
});
