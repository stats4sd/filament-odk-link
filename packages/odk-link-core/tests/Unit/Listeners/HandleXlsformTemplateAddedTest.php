<?php

/** The bodies document the expected behaviour of code removed in C2a; each is re-pointed at the new models at the milestone its skip names. */

use Illuminate\Support\Facades\Bus;
use Spatie\MediaLibrary\HasMedia;
use Stats4sd\OdkLink\Core\Jobs\AddMissingChoiceListStrings;
use Stats4sd\OdkLink\Core\Jobs\FinishLanguageStringImport;
use Stats4sd\OdkLink\Core\Jobs\ImportAllLanguageStrings;
use Stats4sd\OdkLink\Core\Listeners\HandleXlsformTemplateAdded;
use Stats4sd\OdkLink\Core\Models\OdkLink\LanguageString;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Tests\Models\Team;

$fixture = fn () => __DIR__ . '/../../fixtures/valid-form.xlsx';

// F14, F15: nothing imports a workbook because a file was attached. The explicit action does, in one job; the
// job's own cases are in Unit/Jobs/ImportTemplateJobTest.php.
it('creates the template modules (and their template variants) from the workbook', function () {
    prepareImports();
    $template = Template::factory()->create();

    $operation = importWorkbook($template, workbookPath('template-v1.xlsx'));

    $modules = $template->modules()->with('variants')->get();

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($modules)->toHaveCount(4)
        ->and($modules->pluck('key'))->toContain('household', 'crops')
        // one template variant per module, and no owner's
        ->and($modules->every(fn ($module) => $module->variants->count() === 1 && $module->variants[0]->owner_id === null))->toBeTrue()
        ->and(Operation::query()->count())->toBe(1);
});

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
