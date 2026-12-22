<?php

/*
 * U1 to U4 and section 7.2: one guarded entry point for a first upload and for every replacement. It stores
 * the file, starts one run and reads nothing of the workbook itself.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Stats4sd\OdkLink\Core\Actions\ImportTemplate;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Contracts\PlatformUser;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\InvalidWorkbookUpload;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OperationAlreadyRunning;
use Stats4sd\OdkLink\Core\Jobs\ImportTemplateJob;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;
use Stats4sd\OdkLink\Core\Operations\LockKind;
use Stats4sd\OdkLink\Core\Operations\OperationStatus;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Support\TemplateLock;
use Stats4sd\OdkLink\Core\Tests\Models\Team;
use Stats4sd\OdkLink\Core\Tests\Models\User;
use Stats4sd\OdkLink\Core\Tests\Support\GrantTable;
use Stats4sd\OdkLink\Core\Tests\Support\WorkbookBuilder;

beforeEach(fn () => prepareImports());

/** What an upload leaves behind when it is refused: nothing. */
function storedUploads(): array
{
    return ['revisions' => DB::table('odk_template_revisions')->count(), 'media' => DB::table('media')->count(), 'files' => count(Storage::disk('local')->allFiles()), 'operations' => DB::table('odk_operations')->count()];
}

it('is guarded as a change to templates', function () {
    Queue::fake();
    $template = Template::factory()->ownedBy(Team::factory()->create())->create();

    expectGuarded(
        function (Actor $by) use ($template) {
            // Each granted call needs the lock free: the earlier run of this template is finished by hand.
            DB::table('odk_operations')->update(['active_lock' => null, 'status' => 'failed', 'finished_at' => now()]);

            return app(ImportTemplate::class)->handle($by, $template, workbookUpload(workbookPath('template-v1.xlsx')));
        },
        Ability::TemplatesManage,
        $template,
        Access::Change,
    );
});

it('stores nothing for a user who may not import', function () {
    GrantTable::install();
    $template = Template::factory()->create();

    expect(fn () => importWorkbook($template, workbookPath('template-v1.xlsx'), User::create(['name' => 'No grant'])))->toThrow(AccessDenied::class)
        ->and(storedUploads())->toBe(['revisions' => 0, 'media' => 0, 'files' => 0, 'operations' => 0]);
});

it('queues one run that names the stored revision, and records who uploaded it', function () {
    Queue::fake();
    $importer = User::create(['name' => 'Importer']);
    GrantTable::install()->grant($importer, Ability::TemplatesManage, Access::Change);
    $template = Template::factory()->create();

    $operation = app(ImportTemplate::class)->handle(Actor::user($importer), $template, workbookUpload(workbookPath('template-v1.xlsx'), 'Household survey.xlsx'));
    $revision = TemplateRevision::query()->sole();

    expect($operation->status)->toBe(OperationStatus::Queued)
        ->and($operation->type)->toBe(OperationType::TemplateImport)
        ->and($operation->requested_by)->toBe($importer->id)
        ->and($operation->context)->toBe(['checksum' => $revision->checksum, 'revision_id' => $revision->id, 'revision_number' => 1, 'original_filename' => 'Household survey.xlsx'])
        ->and($revision->created_by)->toBe($importer->id)
        ->and($revision->imported_at)->toBeNull()
        ->and($template->refresh()->current_revision_id)->toBeNull()
        ->and($template->modules()->count())->toBe(0)
        ->and(storedUploads())->toBe(['revisions' => 1, 'media' => 1, 'files' => 1, 'operations' => 1]);

    Queue::assertPushed(ImportTemplateJob::class, fn (ImportTemplateJob $job) => $job->operationId === $operation->id && $job->subjectId === $template->id);
    Queue::assertCount(1);
});

it('records the configured platform user as the importer', function () {
    $importer = User::create(['name' => 'Importer']);
    GrantTable::install()->grant($importer, Ability::TemplatesManage, Access::Change);

    $operation = importWorkbook(Template::factory()->create(), workbookPath('template-v1.xlsx'), $importer);

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($operation->requested_by)->toBe($importer->id)
        ->and($operation->requester->is($importer))->toBeTrue()
        ->and(TemplateRevision::query()->sole()->creator->is($importer))->toBeTrue();
});

it('refuses an importer that is not the configured platform user, before anything is stored', function () {
    $stranger = new class extends Illuminate\Foundation\Auth\User implements PlatformUser
    {
        protected $table = 'users';

        public function notify($instance): void {}

        public function routeNotificationFor($driver, $notification = null): mixed
        {
            return null;
        }
    };

    expect(fn () => app(ImportTemplate::class)->handle(Actor::user($stranger), Template::factory()->create(), workbookUpload(workbookPath('template-v1.xlsx'))))
        ->toThrow(InvalidArgumentException::class, 'models.user_model')
        ->and(storedUploads())->toBe(['revisions' => 0, 'media' => 0, 'files' => 0, 'operations' => 0]);
});

it('refuses an import when no language is installed', function () {
    Language::query()->delete();

    expect(fn () => importWorkbook(Template::factory()->create(), workbookPath('template-v1.xlsx')))
        ->toThrow(fn (MissingPrecondition $refusal) => expect($refusal->precondition->code)->toBe('languages.none'))
        ->and(storedUploads())->toBe(['revisions' => 0, 'media' => 0, 'files' => 0, 'operations' => 0]);
});

it('refuses a bad upload by name and stores nothing', function (Closure $file, string $reason) {
    [$path, $name] = $file();

    expect(fn () => importWorkbook(Template::factory()->create(), $path, originalName: $name))
        ->toThrow(fn (InvalidWorkbookUpload $refusal) => expect($refusal->reason())->toBe($reason))
        ->and(storedUploads())->toBe(['revisions' => 0, 'media' => 0, 'files' => 0, 'operations' => 0]);
})->with([
    'no file' => [fn () => [sys_get_temp_dir() . '/odk-link-no-such-file.xlsx', 'survey.xlsx'], 'missing'],
    'a csv' => [fn () => [workbookPath('attachments/villages.csv'), 'villages.csv'], 'not_xlsx'],
    'an empty file' => [function () {
        $path = WorkbookBuilder::temporaryPath();
        file_put_contents($path, '');

        return [$path, 'empty.xlsx'];
    }, 'empty'],
    'over the size limit' => [function () {
        config()->set('odk-link.import.max_file_kilobytes', 1);

        return [workbookPath('template-v1.xlsx'), 'survey.xlsx'];
    }, 'too_large'],
]);

it('accepts a text file renamed to xlsx and fails its run with an issue, never another exception', function () {
    $path = WorkbookBuilder::temporaryPath();
    file_put_contents($path, 'this is not a workbook');
    $template = Template::factory()->create();

    $operation = importWorkbook($template, $path);

    expect($operation->status)->toBe(OperationStatus::Failed)
        ->and($operation->failure_code)->toBe('workbook_invalid')
        ->and(importIssues($operation, 'file_unreadable'))->toHaveCount(1)
        ->and(importIssues($operation)[0]->source->value)->toBe('local')
        ->and($template->refresh()->current_revision_id)->toBeNull();
});

it('reports every local problem of a workbook with no survey sheet or an empty one', function (Closure $path, string $code) {
    $operation = importWorkbook(Template::factory()->create(), $path());

    expect($operation->failure_code)->toBe('workbook_invalid')
        ->and(collect(importIssues($operation))->filter->isError()->pluck('code')->all())->toContain($code)
        ->and(json_encode($operation->errors))->not->toContain('Exception');
})->with([
    'no survey sheet' => [fn () => WorkbookBuilder::small()->withoutSheet('survey')->path(), 'sheet_missing'],
    'an empty survey sheet' => [fn () => WorkbookBuilder::small()->sheet('survey', [])->path(), 'sheet_empty'],
]);

it('uses the same action for a replacement, and keeps the title and the Central form id', function () {
    $template = importedTemplate();
    $identity = $template->only(['title', 'central_form_id']);

    $operation = importWorkbook($template, workbookPath('template-v2.xlsx'));

    expect($operation->status)->toBe(OperationStatus::Succeeded)
        ->and($template->refresh()->only(['title', 'central_form_id']))->toBe($identity)
        ->and($template->currentRevision->number)->toBe(2);
});

it('refuses a second import while one is queued, and while one is running, and stores nothing for it', function () {
    Queue::fake();
    $template = Template::factory()->create();
    $first = app(ImportTemplate::class)->handle(Actor::system('test'), $template, workbookUpload(workbookPath('template-v1.xlsx')));
    $stored = storedUploads();

    expect(fn () => importWorkbook($template, workbookPath('template-v2.xlsx')))
        ->toThrow(fn (OperationAlreadyRunning $refusal) => expect($refusal->operationId)->toBe($first->id))
        ->and(storedUploads())->toBe($stored);

    operations()->claim($first->id);

    expect(fn () => importWorkbook($template, workbookPath('template-v2.xlsx')))
        ->toThrow(fn (OperationAlreadyRunning $refusal) => expect($refusal->operationId)->toBe($first->id))
        ->and(storedUploads())->toBe($stored);
});

it('lets another template import while the first is running', function () {
    Queue::fake();
    $first = Template::factory()->create();
    app(ImportTemplate::class)->handle(Actor::system('test'), $first, workbookUpload(workbookPath('template-v1.xlsx')));

    $operation = app(ImportTemplate::class)->handle(Actor::system('test'), Template::factory()->create(), workbookUpload(workbookPath('template-v1.xlsx')));

    expect($operation->status)->toBe(OperationStatus::Queued);
});

it('takes the template lock inside the starting transaction, once the run holds its own lock', function () {
    Queue::fake();
    $template = Template::factory()->create();

    $lock = new class extends TemplateLock
    {
        /** @var list<string|null> The status of the template's unfinished run at each call, null when there is none. */
        public array $calls = [];

        public function exclusive(Template $template): void
        {
            $this->calls[] = DB::table('odk_operations')->where('subject_type', 'odk_template')->where('subject_id', $template->id)->whereNotNull('active_lock')->value('status');

            parent::exclusive($template);
        }
    };
    app()->instance(TemplateLock::class, $lock);

    app(ImportTemplate::class)->handle(Actor::system('test'), $template, workbookUpload(workbookPath('template-v1.xlsx')));

    // First to number the revision, before any run exists; then inside start(), after the run's row is inserted.
    expect($lock->calls)->toBe([null, 'queued']);
});

it('fails the start and keeps nothing when the revision is gone before the run is recorded', function () {
    Queue::fake();
    $template = Template::factory()->create();

    $lock = new class extends TemplateLock
    {
        public int $calls = 0;

        public function exclusive(Template $template): void
        {
            parent::exclusive($template);

            if (++$this->calls === 2) {
                DB::table('odk_template_revisions')->where('template_id', $template->id)->update(['imported_at' => now()]);
            }
        }
    };
    app()->instance(TemplateLock::class, $lock);

    expect(fn () => app(ImportTemplate::class)->handle(Actor::system('test'), $template, workbookUpload(workbookPath('template-v1.xlsx'))))->toThrow(LogicException::class)
        ->and(storedUploads())->toBe(['revisions' => 0, 'media' => 0, 'files' => 0, 'operations' => 0])
        ->and(operations()->active($template, LockKind::TemplateImport))->toBeNull();
});
