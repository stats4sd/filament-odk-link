<?php

/*
 * U1, U2: asking what an import would find never stores anything, never calls ODK Central and never
 * answers a bad file with anything but a named refusal or a list of issues.
 */

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Stats4sd\OdkLink\Core\Actions\InspectTemplateWorkbook;
use Stats4sd\OdkLink\Core\Actions\WorkbookInspection;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\InvalidWorkbookUpload;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookIssue;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookUpload;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

function installWorkbookLanguages(string ...$tags): void
{
    foreach ($tags === [] ? ['en', 'fr', 'fr-SN'] : $tags as $tag) {
        Language::factory()->create(['tag' => $tag, 'name' => "Language {$tag}"]);
    }
}

function inspectWorkbook(string $path, ?string $originalName = null, ?Template $template = null): WorkbookInspection
{
    return app(InspectTemplateWorkbook::class)->handle(Actor::system('test'), new WorkbookUpload($path, $originalName ?? basename($path)), $template);
}

/** @return list<string> */
function inspectionErrorCodes(WorkbookInspection $inspection): array
{
    return array_values(array_map(fn (WorkbookIssue $issue) => $issue->code, array_filter($inspection->issues, fn (WorkbookIssue $issue) => $issue->isError())));
}

it('is guarded as a change to templates', function () {
    installWorkbookLanguages();
    $template = Template::factory()->ownedBy(Team::factory()->create())->create();
    $file = new WorkbookUpload(workbookPath('template-v1.xlsx'), 'template-v1.xlsx');

    expectGuarded(
        fn (Actor $by, ?Team $owner = null) => app(InspectTemplateWorkbook::class)->handle($by, $file, $template, $owner),
        Ability::TemplatesManage,
        $template,
        Access::Change,
    );
});

it('asks the gate at platform scope when no template or owner is named, and at the owner\'s when one is', function () {
    installWorkbookLanguages();
    $grants = GrantTable::install();
    $team = Team::factory()->create();
    $platformUser = User::create(['name' => 'Platform admin']);
    $teamUser = User::create(['name' => 'Team admin']);
    $grants->grant($platformUser, Ability::TemplatesManage, Access::Change);
    $grants->grant($teamUser, Ability::TemplatesManage, Access::Change, $team);
    $file = new WorkbookUpload(workbookPath('template-v1.xlsx'), 'template-v1.xlsx');
    $inspect = fn (User $user, ?Team $owner = null, ?Template $template = null) => app(InspectTemplateWorkbook::class)->handle(Actor::user($user), $file, $template, $owner);

    expect($inspect($platformUser)->importable)->toBeTrue()
        ->and($inspect($teamUser, $team)->importable)->toBeTrue()
        ->and($inspect($platformUser, null, Template::factory()->create())->importable)->toBeTrue()
        ->and(fn () => $inspect($teamUser))->toThrow(AccessDenied::class)
        ->and(fn () => $inspect($platformUser, $team))->toThrow(AccessDenied::class)
        ->and(fn () => $inspect($teamUser, null, Template::factory()->create()))->toThrow(AccessDenied::class);
});

it('describes the template fixture without storing anything', function () {
    installWorkbookLanguages();
    $path = workbookPath('template-v1.xlsx');

    $inspection = inspectWorkbook($path);

    expect($inspection->importable)->toBeTrue()
        ->and($inspection->issues)->toBe([])
        ->and($inspection->checksum)->toBe(hash_file('sha256', $path))
        ->and($inspection->summary)->toBe([
            'modules' => ['household', 'crops', 'livelihoods', 'closing'],
            'languages' => ['en', 'fr', 'fr-SN'],
            'questions' => 20,
            'choice_lists' => 5,
            'choices' => 15,
            'repeats' => ['/crop_rep', '/crop_rep/plot_rep', '/asset_rep'],
            'attachments' => ['villages.csv', 'farms.csv', 'logo.png'],
            'default_language' => 'en',
        ]);
});

it('issues one select, on the languages, and no write', function (Closure $template) {
    installWorkbookLanguages();
    $template = $template();
    Http::fake();
    Queue::fake();
    $rowCounts = fn () => array_map(fn (string $table) => DB::table($table)->count(), array_combine(odkTables(), odkTables()));
    $before = $rowCounts();
    $mediaBefore = DB::table('media')->count();

    DB::flushQueryLog();
    DB::enableQueryLog();
    inspectWorkbook(workbookPath('template-v1.xlsx'), template: $template);
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1)
        ->and($queries[0])->toBe('select `tag` from `odk_languages`')
        ->and($rowCounts())->toBe($before)
        ->and(DB::table('media')->count())->toBe($mediaBefore);

    Http::assertNothingSent();
    Queue::assertNothingPushed();
})->with([
    'no template' => [fn () => null],
    'a shared template' => [fn () => Template::factory()->create()],
]);

it('uses the installed languages, so a workbook is importable only once its languages are', function () {
    installWorkbookLanguages('en', 'fr');

    $inspection = inspectWorkbook(workbookPath('template-v1.xlsx'));

    expect($inspection->importable)->toBeFalse()
        ->and(inspectionErrorCodes($inspection))->toBe(['language_unknown'])
        ->and($inspection->summary['languages'])->toBe(['en', 'fr']);
});

it('returns the issues of a workbook with warnings and stays importable', function () {
    installWorkbookLanguages();

    $inspection = inspectWorkbook(workbookPath('warnings/unused-choice-list.xlsx'));

    expect($inspection->importable)->toBeTrue()
        ->and(array_map(fn (WorkbookIssue $issue) => $issue->code, $inspection->issues))->toBe(['unused_choice_list']);
});

it('returns every issue of a workbook, reader, parser and validator together, in sheet and row order', function () {
    installWorkbookLanguages('en');
    $path = WorkbookBuilder::small()
        ->survey([
            ['module' => 'people', 'type' => 'select_one colours', 'name' => 'colour', 'label::English (en)' => 'Colour', 'localisable_module' => 'yes'],
            ['module' => null, 'type' => 'text', 'name' => 'homeless', 'label::English (en)' => 'Homeless'],
        ])
        ->sheet('entities', [['dataset'], ['farms']])
        ->path();

    $inspection = inspectWorkbook($path);

    expect($inspection->importable)->toBeFalse()
        ->and(array_map(fn (WorkbookIssue $issue) => [$issue->code, $issue->sheet, $issue->row], $inspection->issues))->toBe([
            ['column_ignored', 'survey', 1],
            ['choice_list_missing', 'survey', 2],
            ['module_missing', 'survey', 3],
            ['unused_choice_list', 'choices', 2],
            ['sheet_ignored', 'entities', null],
        ])
        ->and($inspection->summary['modules'])->toBe(['people']);
});

it('refuses an upload before reading it', function (Closure $upload, string $reason) {
    installWorkbookLanguages();
    config()->set('odk-link.import.max_file_kilobytes', 8);
    [$path, $originalName] = $upload();

    try {
        inspectWorkbook($path, $originalName);
        $this->fail('The upload was not refused.');
    } catch (InvalidWorkbookUpload $exception) {
        expect($exception->reason())->toBe($reason)
            ->and($exception->getMessage())->toBe(trans("odk-link::import.upload.{$reason}", ['max' => 8]));
    }
})->with([
    'no file' => [fn () => [sys_get_temp_dir() . '/odk-link-no-such-upload.xlsx', 'workbook.xlsx'], 'missing'],
    'an empty path' => [fn () => ['', 'workbook.xlsx'], 'missing'],
    'a directory' => [fn () => [sys_get_temp_dir(), 'workbook.xlsx'], 'missing'],
    'a .csv' => [fn () => [workbookPath('attachments/villages.csv'), 'villages.csv'], 'not_xlsx'],
    'an .xls name' => [fn () => [workbookPath('malformed/or-other.xlsx'), 'workbook.xls'], 'not_xlsx'],
    'a macro-enabled name' => [fn () => [workbookPath('malformed/or-other.xlsx'), 'workbook.xlsm'], 'not_xlsx'],
    'no extension' => [fn () => [workbookPath('malformed/or-other.xlsx'), 'xlsx'], 'not_xlsx'],
    'an empty file' => [function () {
        file_put_contents($path = WorkbookBuilder::temporaryPath(), '');

        return [$path, 'empty.xlsx'];
    }, 'empty'],
    'a file over the size limit' => [fn () => [workbookPath('template-v1.xlsx'), 'template-v1.xlsx'], 'too_large'],
]);

it('accepts a file at the size limit and an upper-case extension', function () {
    installWorkbookLanguages();
    $path = workbookPath('malformed/or-other.xlsx');
    config()->set('odk-link.import.max_file_kilobytes', (int) ceil(filesize($path) / 1024));

    expect(inspectionErrorCodes(inspectWorkbook($path, 'WORKBOOK.XLSX')))->toBe(['or_other_unsupported']);
});

it('answers a file that is not a workbook with an issue, never another exception', function (Closure $path, string $code) {
    installWorkbookLanguages();

    $inspection = inspectWorkbook($path(), 'workbook.xlsx');

    expect($inspection->importable)->toBeFalse()
        ->and(inspectionErrorCodes($inspection))->toBe([$code])
        ->and($inspection->summary['modules'])->toBe([])
        ->and($inspection->summary['questions'])->toBe(0);
})->with([
    'a text file renamed .xlsx' => [function () {
        file_put_contents($path = WorkbookBuilder::temporaryPath(), "module,type,name\npeople,text,q1\n");

        return $path;
    }, 'file_unreadable'],
    'a csv renamed .xlsx' => [fn () => workbookPath('attachments/villages.csv'), 'file_unreadable'],
    'an image renamed .xlsx' => [fn () => workbookPath('attachments/logo.png'), 'file_unreadable'],
    'no survey sheet' => [fn () => WorkbookBuilder::small()->withoutSheet('survey')->path(), 'sheet_missing'],
    'an empty survey sheet' => [fn () => WorkbookBuilder::small()->sheet('survey', [['module', 'type', 'name']])->path(), 'sheet_empty'],
]);

it('refuses a workbook with more rows than the configured limit', function () {
    installWorkbookLanguages();
    config()->set('odk-link.import.max_rows', 10);

    $inspection = inspectWorkbook(workbookPath('template-v1.xlsx'));

    expect(inspectionErrorCodes($inspection))->toBe(['too_many_rows'])
        ->and($inspection->issues[0]->params)->toBe(['sheet' => 'survey', 'limit' => 10]);
});

it('reads the limits with their defaults when a published config has no import block', function () {
    installWorkbookLanguages();
    config()->set('odk-link.import', null);

    expect(InspectTemplateWorkbook::maxFileKilobytes())->toBe(10240)
        ->and(InspectTemplateWorkbook::maxRows())->toBe(20000)
        ->and(inspectWorkbook(workbookPath('template-v1.xlsx'))->importable)->toBeTrue();
});

it('ships the limits in the package config', function () {
    expect(config('odk-link.import.max_file_kilobytes'))->toBe(10240)
        ->and(config('odk-link.import.max_rows'))->toBe(20000);
});

it('refuses to inspect anything while no language is installed', function () {
    try {
        inspectWorkbook(workbookPath('template-v1.xlsx'));
        $this->fail('The inspection was not refused.');
    } catch (MissingPrecondition $exception) {
        expect($exception->preconditionCode())->toBe('languages.none');
    }
});

it('takes an uploaded file with the name its author gave it', function () {
    installWorkbookLanguages();
    $upload = new UploadedFile(workbookPath('template-v1.xlsx'), 'My household survey.xlsx', test: true);
    $file = WorkbookUpload::fromUploadedFile($upload);

    expect($file->originalName)->toBe('My household survey.xlsx')
        ->and($file->path)->toBe(realpath(workbookPath('template-v1.xlsx')))
        ->and(app(InspectTemplateWorkbook::class)->handle(Actor::system('test'), $file)->importable)->toBeTrue();
});
