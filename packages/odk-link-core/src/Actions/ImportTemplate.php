<?php

namespace Stats4sd\OdkLink\Core\Actions;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use LogicException;
use Stats4sd\OdkLink\Core\Authorization\Ability;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\InvalidWorkbookUpload;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\OperationAlreadyRunning;
use Stats4sd\OdkLink\Core\Exceptions\OperationDispatchFailed;
use Stats4sd\OdkLink\Core\Exceptions\OwnerArchiving;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Host\HostEnvironment;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookUpload;
use Stats4sd\OdkLink\Core\Jobs\ImportTemplateJob;
use Stats4sd\OdkLink\Core\Models\Language;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;
use Stats4sd\OdkLink\Core\Operations\LockKind;
use Stats4sd\OdkLink\Core\Operations\Operations;
use Stats4sd\OdkLink\Core\Operations\OperationType;
use Stats4sd\OdkLink\Core\Operations\Redactor;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;
use Stats4sd\OdkLink\Core\Support\TemplateLock;
use Throwable;

/**
 * Stores an uploaded workbook as a new revision of a template and queues its import. The one entry point
 * for a first upload and for every replacement.
 *
 * The workbook is checked and applied by the job: the template changes only if the whole import succeeds.
 * Nothing here reads the workbook's content.
 */
class ImportTemplate
{
    private const int LOCK_WAIT_TIMEOUT = 1205;

    public function __construct(
        private AccessGate $gate,
        private Operations $operations,
        private ConfiguredModels $models,
        private TemplateLock $lock,
    ) {}

    /**
     * Returns the queued operation; `context.revision_id` names the revision.
     *
     * @throws AccessDenied|OwnerInactive|OwnerArchiving
     * @throws MissingPrecondition no language is installed
     * @throws InvalidWorkbookUpload missing, not .xlsx, too large or empty; nothing is stored
     * @throws OperationAlreadyRunning an import of this template is queued or running; nothing is stored
     * @throws OperationDispatchFailed the run is recorded as failed and its revision kept
     */
    public function handle(Actor $by, Template $template, WorkbookUpload $file): Operation
    {
        // start() asks the gate again. Asking first means a denied user causes no file write.
        $this->models->validateUser($by->platformUser());
        $this->gate->authorize($by, Ability::TemplatesManage, Access::Change, $template);

        if (! Language::query()->exists()) {
            throw MissingPrecondition::because(HostEnvironment::noLanguages());
        }

        $file->assertAcceptable(InspectTemplateWorkbook::maxFileKilobytes());

        // A cheap early refusal, so a second upload stores nothing. The insert in start() is the authority.
        $running = $this->operations->active($template, LockKind::TemplateImport);

        if ($running !== null && $running->expires_at->isFuture()) {
            throw OperationAlreadyRunning::heldBy($running->id);
        }

        $checksum = $file->checksum();
        $revision = $this->createRevision($by, $template, $file, $checksum);

        try {
            // Outside any transaction of this action: on a remote disk this is an HTTP call.
            $revision->addMedia($file->path)
                ->preservingOriginal()
                ->usingName("template-{$template->getKey()}-r{$revision->number}")
                ->usingFileName("template-{$template->getKey()}-r{$revision->number}.xlsx")
                ->toMediaCollection(TemplateRevision::WORKBOOK_COLLECTION);

            return $this->operations->start(
                OperationType::TemplateImport,
                $template,
                $by,
                context: [
                    'revision_id' => $revision->id,
                    'revision_number' => $revision->number,
                    'checksum' => $checksum,
                    'original_filename' => $revision->original_filename,
                ],
                job: fn (Operation $operation) => ImportTemplateJob::for($operation),
                within: fn () => $this->confirmRevision($template, $revision),
            );
        } catch (OperationDispatchFailed $exception) {
            // The run exists and is recorded as failed: its revision stays as what was refused.
            throw $exception;
        } catch (Throwable $exception) {
            // No run was started for this revision, so nothing would ever name it. Its file goes with it.
            $this->discard($revision);

            throw $exception;
        }
    }

    /**
     * A short transaction of its own: the number is the next one under the template lock, backed by the
     * unique key. A wait on that lock that times out means another import holds the template.
     *
     * @throws OperationAlreadyRunning
     */
    private function createRevision(Actor $by, Template $template, WorkbookUpload $file, string $checksum): TemplateRevision
    {
        try {
            return $template->getConnection()->transaction(function () use ($by, $template, $file, $checksum): TemplateRevision {
                $this->lock->exclusive($template);

                return TemplateRevision::query()->create([
                    'template_id' => $template->getKey(),
                    'number' => (int) TemplateRevision::query()->where('template_id', $template->getKey())->max('number') + 1,
                    'checksum' => $checksum,
                    'original_filename' => self::displayName($file->originalName),
                    'created_by' => $by->platformUser()?->getKey(),
                ]);
            });
        } catch (QueryException $exception) {
            if (($exception->errorInfo[1] ?? null) !== self::LOCK_WAIT_TIMEOUT) {
                throw $exception;
            }

            throw OperationAlreadyRunning::heldBy(null, $exception);
        }
    }

    /**
     * Runs inside the starting transaction, with the operation's lock just taken. It writes nothing: it holds
     * the template until the start commits and confirms that the revision is still there to import.
     */
    private function confirmRevision(Template $template, TemplateRevision $revision): void
    {
        $this->lock->exclusive($template);

        $waiting = $revision->getConnection()->table('odk_template_revisions')
            ->where('id', $revision->getKey())
            ->where('template_id', $template->getKey())
            ->whereNull('imported_at')
            ->lockForUpdate()
            ->exists();

        if (! $waiting) {
            throw new LogicException('The revision to import was removed or imported before its import could start.');
        }
    }

    /** Removes a revision no run was started for. A failure here is logged and never hides why the start failed. */
    private function discard(TemplateRevision $revision): void
    {
        try {
            $revision->delete();
        } catch (Throwable $exception) {
            Log::warning('ODK Link could not remove the revision of an import that did not start.', [
                'revision_id' => $revision->getKey(),
                'exception_class' => $exception::class,
                'detail' => app(Redactor::class)->exception($exception),
            ]);
        }
    }

    /**
     * The name the uploader gave the file, kept for display only. It comes from the browser, so it is cut
     * down to a plain file name: no directory, no control character, at most 255 characters. It never names
     * the stored file.
     */
    private static function displayName(string $originalName): string
    {
        $name = basename(str_replace('\\', '/', mb_scrub($originalName)));
        $name = trim(mb_substr((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $name), 0, 255));

        return $name === '' ? 'workbook.xlsx' : $name;
    }
}
