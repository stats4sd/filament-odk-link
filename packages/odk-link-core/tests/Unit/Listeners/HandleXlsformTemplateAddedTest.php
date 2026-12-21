<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use Illuminate\Support\Facades\Bus;
use Spatie\MediaLibrary\HasMedia;
use Stats4sd\OdkLink\Core\Jobs\AddMissingChoiceListStrings;
use Stats4sd\OdkLink\Core\Jobs\FinishLanguageStringImport;
use Stats4sd\OdkLink\Core\Jobs\ImportAllLanguageStrings;
use Stats4sd\OdkLink\Core\Listeners\HandleXlsformTemplateAdded;
use Stats4sd\OdkLink\Core\Models\OdkLink\LanguageString;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

$fixture = fn () => __DIR__ . '/../../fixtures/valid-form.xlsx';

it('creates the template modules (and default versions) from the workbook', function () use ($fixture) {
    $template = makeXlsformTemplate('Valid Test Form');

    $defaultVersions = (new HandleXlsformTemplateAdded)->createModules($fixture(), $template);

    expect($template->xlsformModules()->count())->toBe(3)
        ->and($template->xlsformModules()->pluck('name'))->toContain('demographics', 'repeats')
        // one default module version returned per module
        ->and($defaultVersions)->toHaveCount(3)
        ->and($defaultVersions->every(fn ($v) => $v->is_default))->toBeTrue();
})->skip(restoreIn('C3', 'F14, F15', 'the media-event listener was removed; an explicit C3 action imports the workbook'));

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
