<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use Illuminate\Support\Facades\Bus;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Stats4sd\OdkLink\Core\Jobs\AddMissingChoiceListStrings;
use Stats4sd\OdkLink\Core\Jobs\FinishChoiceListEntryImport;
use Stats4sd\OdkLink\Core\Jobs\FinishLanguageStringImport;
use Stats4sd\OdkLink\Core\Jobs\FinishSurveyRowImport;
use Stats4sd\OdkLink\Core\Jobs\FinishXlsformTemplateImport;
use Stats4sd\OdkLink\Core\Jobs\ImportAllLanguageStrings;
use Stats4sd\OdkLink\Core\Jobs\LinkModuleVersionToLocales;
use Stats4sd\OdkLink\Core\Jobs\PrepareSurveyRowPaths;
use Stats4sd\OdkLink\Core\Listeners\HandleXlsformTemplateAdded;
use Stats4sd\OdkLink\Core\Models\OdkLink\LanguageString;
use Stats4sd\OdkLink\Core\Models\OdkLink\XlsformModule;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

$fixture = fn () => __DIR__ . '/../../fixtures/valid-form.xlsx';

it('ignores media added to models that are not templates or module versions', function () {
    // A Media whose owning model is a Team must not trigger any import work.
    $media = new Media;
    $media->setRelation('model', new Team(['name' => 'Acme']));

    Bus::fake();

    (new HandleXlsformTemplateAdded)->handle(new MediaHasBeenAddedEvent($media));

    Bus::assertNothingDispatched();
    expect(XlsformModule::count())->toBe(0);
})->skip(retireWithApproval('F14', 'tests the media-event orchestration the design removes'));

it('creates the template modules (and default versions) from the workbook', function () use ($fixture) {
    $template = makeXlsformTemplate('Valid Test Form');

    $defaultVersions = (new HandleXlsformTemplateAdded)->createModules($fixture(), $template);

    expect($template->xlsformModules()->count())->toBe(3)
        ->and($template->xlsformModules()->pluck('name'))->toContain('demographics', 'repeats')
        // one default module version returned per module
        ->and($defaultVersions)->toHaveCount(3)
        ->and($defaultVersions->every(fn ($v) => $v->is_default))->toBeTrue();
})->skip(restoreIn('C3', 'F14, F15', 'the media-event listener was removed; an explicit C3 action imports the workbook'));

it('queues the import-completion chain in order for a template', function () use ($fixture) {
    $template = makeXlsformTemplate('Valid Test Form');

    Bus::fake();

    (new HandleXlsformTemplateAdded)->processXlsformTemplate($fixture(), $template);

    // maatwebsite/excel wraps the workbook read in its own QueueImport job and
    // appends our completion jobs to that job's chain. Pull the chained jobs out
    // and keep only this package's, asserting they run in the declared order.
    $bus = Bus::getFacadeRoot();
    $commandsProp = (new ReflectionClass($bus))->getProperty('commands');
    $commandsProp->setAccessible(true);

    $packageJobs = [];
    foreach ($commandsProp->getValue($bus) as $instances) {
        foreach ($instances as $command) {
            $chainedProp = (new ReflectionObject($command))->getProperty('chained');
            $chainedProp->setAccessible(true);
            foreach ((array) $chainedProp->getValue($command) as $serialized) {
                $job = unserialize($serialized);
                if (str_starts_with($job::class, 'Stats4sd\\OdkLink\\Core\\Jobs\\')) {
                    $packageJobs[] = $job::class;
                }
            }
        }
    }

    expect($packageJobs)->toBe([
        PrepareSurveyRowPaths::class,
        FinishSurveyRowImport::class,
        FinishChoiceListEntryImport::class,
        LinkModuleVersionToLocales::class,
        ImportAllLanguageStrings::class,
        FinishXlsformTemplateImport::class,
    ]);
})->skip(retireWithApproval('F14 / L63', 'tests the queued chain order of the removed listener; L63 replaces ordering'));

it('passes the supplied workbook through an owner-backed module import without owner media support', function () use ($fixture) {
    $owner = Team::factory()->create();
    $version = addModuleVersion(makeXlsformTemplate(), 'demographics');
    $version->updateQuietly(['owner_id' => $owner->id]);
    $row = $version->surveyRows()->create(['type' => 'text', 'name' => 'full_name', 'row_number' => 2]);
    makeLocale();
    makeLanguageStringType();
    makeLanguageStringType('hint');

    Bus::fake();
    (new HandleXlsformTemplateAdded)->processXlsformTemplate($fixture(), $version);
    $commands = (new ReflectionObject(Bus::getFacadeRoot()))->getProperty('commands')->getValue(Bus::getFacadeRoot());
    $languageJob = null;
    foreach ($commands as $instances) {
        foreach ($instances as $command) {
            foreach ($command->chained as $serialized) {
                $job = unserialize($serialized);
                if ($job instanceof ImportAllLanguageStrings) {
                    $languageJob = $job;
                }
            }
        }
    }

    expect($owner)->not->toBeInstanceOf(HasMedia::class)
        ->and($languageJob)->toBeInstanceOf(ImportAllLanguageStrings::class)
        ->and($languageJob->filePath)->toBe($fixture())
        ->and($languageJob->translatableHeadings->flatten())->not->toBeEmpty();

    $languageJob->handle();
    expect($languageJob->filePath)->toBe($fixture())
        ->and(LanguageString::where('linked_entry_id', $row->id)->where('linked_entry_type', $row::class)->value('text'))->toBe('What is your name?');
    Bus::assertDispatchedSync(FinishLanguageStringImport::class);
    Bus::assertDispatchedSync(AddMissingChoiceListStrings::class);
})->skip(restoreIn('C4', 'L50', 'the media-event listener was removed; owner module replacement from a supplied workbook'));
