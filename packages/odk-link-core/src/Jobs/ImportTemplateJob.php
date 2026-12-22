<?php

namespace Stats4sd\OdkLink\Core\Jobs;

use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Stats4sd\OdkLink\Core\Central\WorkbookChecker;
use Stats4sd\OdkLink\Core\Central\WorkbookCheckStatus;
use Stats4sd\OdkLink\Core\Events\TemplateImportCompleted;
use Stats4sd\OdkLink\Core\Exceptions\ImportRefused;
use Stats4sd\OdkLink\Core\Imports\Template\TemplateImporter;
use Stats4sd\OdkLink\Core\Imports\Template\TemplateImportReport;
use Stats4sd\OdkLink\Core\Imports\Template\WorkbookLoader;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueBag;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookIssue;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Models\TemplateRevision;
use Stats4sd\OdkLink\Core\Operations\OperationFailure;
use Stats4sd\OdkLink\Core\Operations\OperationHandle;
use Stats4sd\OdkLink\Core\Operations\OperationJob;
use Stats4sd\OdkLink\Core\Operations\Operations;
use Stats4sd\OdkLink\Core\Support\TemplateLock;
use Throwable;

/**
 * The one job of a template import. It fans nothing out, so the number of workers cannot change the result.
 *
 * It reads and checks the stored workbook outside any transaction, then applies it in a single
 * `Operations::write()` that also completes the run: a superseded worker's content rolls back with its
 * failed completion, and any failure leaves the template, its current revision and every owner's content
 * exactly as they were. Nothing is deployed, republished or sent to ODK Central for any form: the one request
 * is the check of the workbook, on the template's own check form in the platform's project.
 */
class ImportTemplateJob extends OperationJob
{
    public const string WorkbookInvalid = 'workbook_invalid';

    public const string RejectedByCentral = 'workbook_rejected_by_central';

    /** ODK Central is not configured or did not answer: a workbook it has not checked is never imported. */
    public const string CentralCheckUnavailable = 'central_check_unavailable';

    public const string RevisionMissing = 'revision_missing';

    private const int DEFAULT_MAX_STORED_ISSUES = 500;

    public static function for(Operation $operation): self
    {
        return new self($operation->id, $operation->subject_type, $operation->subject_id, $operation->owner_id);
    }

    protected function run(OperationHandle $handle): void
    {
        $operations = app(Operations::class);
        $operations->checkpoint($handle, 'reading');

        $operation = Operation::query()->findOrFail($this->operationId);
        $template = Template::query()->findOrFail($this->subjectId);
        $revision = TemplateRevision::query()
            ->where('template_id', $template->getKey())
            ->find($operation->context['revision_id'] ?? null);
        $media = $revision?->getFirstMedia(TemplateRevision::WORKBOOK_COLLECTION);

        if ($revision === null || $media === null) {
            $operations->fail($handle, new OperationFailure(self::RevisionMissing));

            return;
        }

        if ($this->isIdenticalToCurrent($template, $revision)) {
            $this->recordIdenticalUpload($operations, $handle, $operation, $template, $revision);

            return;
        }

        $path = $this->localCopy($media, $revision->checksum);

        if ($path === null) {
            $operations->fail($handle, new OperationFailure(self::RevisionMissing));

            return;
        }

        try {
            $this->import($operations, $handle, $operation, $template, $revision, $path);
        } finally {
            @unlink($path);
        }
    }

    private function import(Operations $operations, OperationHandle $handle, Operation $operation, Template $template, TemplateRevision $revision, string $path): void
    {
        $operations->checkpoint($handle, 'validating');
        [$workbook, $issues] = app(WorkbookLoader::class)->load($path);

        $operations->checkpoint($handle, 'validated', $this->issueCounts($issues), $this->issueContext($issues));

        if ($issues->hasErrors()) {
            $operations->fail($handle, new OperationFailure(self::WorkbookInvalid, ['errors' => count($issues->errors())]));

            return;
        }

        // Checkpointed before the call, and never inside a transaction: it is a request to another server.
        $operations->checkpoint($handle, 'checking_with_central');
        $check = app(WorkbookChecker::class)->check($template, $path);

        if (! $check->status->answered()) {
            // Global: an outage during ten imports is one cause, and administrators hear of it once.
            $operations->fail($handle, new OperationFailure(
                self::CentralCheckUnavailable,
                params: ['reason' => $check->status->value],
                central: $check->central,
                global: true,
            ));

            return;
        }

        $issues->merge($check->issues);

        if ($check->status === WorkbookCheckStatus::Rejected) {
            $operations->checkpoint($handle, counts: $this->issueCounts($issues), context: $this->issueContext($issues));
            $operations->fail($handle, new OperationFailure(self::RejectedByCentral, central: $check->central));

            return;
        }

        $operations->checkpoint($handle, 'applying', $this->issueCounts($issues), $this->issueContext($issues));

        try {
            $operations->write($handle, function () use ($operations, $handle, $operation, $template, $revision, $workbook, $issues): void {
                $report = app(TemplateImporter::class)->apply($template, $revision, $workbook);
                $issues->merge($report->issues());

                $operations->checkpoint($handle, 'applied', context: [
                    ...$this->issueContext($issues),
                    'report' => ['changed' => $report->changed(), 'identical' => false],
                ]);

                $operations->complete(
                    $handle,
                    $this->completed($operation, $template, $revision, $report->changed(), count($issues->warnings())),
                    [...$report->counts(), ...$this->issueCounts($issues)],
                );
            });
        } catch (ImportRefused $refused) {
            // The transaction has rolled back: the template is as it was. What refused it is kept on the run.
            $issues->merge($refused->issues);
            $operations->checkpoint($handle, counts: $this->issueCounts($issues), context: $this->issueContext($issues));
            $operations->fail($handle, new OperationFailure(self::WorkbookInvalid, ['errors' => count($issues->errors())]));
        }
    }

    private function isIdenticalToCurrent(Template $template, TemplateRevision $revision): bool
    {
        $current = $template->currentRevision;

        return $current !== null && $current->isNot($revision) && hash_equals($current->checksum, $revision->checksum);
    }

    /** The same bytes as the current revision: history is added and nothing else changes. */
    private function recordIdenticalUpload(Operations $operations, OperationHandle $handle, Operation $operation, Template $template, TemplateRevision $revision): void
    {
        $operations->write($handle, function () use ($operations, $handle, $operation, $template, $revision): void {
            app(TemplateLock::class)->exclusive($template);
            app(TemplateImporter::class)->makeCurrent($template, $revision);

            $operations->checkpoint($handle, 'applied', context: [
                'issues' => [],
                'report' => ['changed' => false, 'identical' => true],
            ]);

            $operations->complete(
                $handle,
                $this->completed($operation, $template, $revision, changed: false, warnings: 0),
                [...(new TemplateImportReport)->counts()],
            );
        });
    }

    private function completed(Operation $operation, Template $template, TemplateRevision $revision, bool $changed, int $warnings): TemplateImportCompleted
    {
        return new TemplateImportCompleted(
            templateId: (int) $template->getKey(),
            revisionId: (int) $revision->getKey(),
            revisionNumber: (int) $revision->number,
            operationId: $this->operationId,
            ownerId: $template->ownerId(),
            requestedBy: $operation->requested_by,
            changed: $changed,
            warnings: $warnings,
        );
    }

    /**
     * Copies the stored workbook to a local temporary file, which the caller removes. Null when the file
     * cannot be read or is not the file that was uploaded.
     */
    private function localCopy(Media $media, string $checksum): ?string
    {
        $path = tempnam(sys_get_temp_dir(), 'odk-link-import-');

        if ($path === false) {
            return null;
        }

        try {
            $stream = $media->stream();
            $target = fopen($path, 'wb');
            $copied = is_resource($stream) && $target !== false && stream_copy_to_stream($stream, $target) !== false;

            if ($target !== false) {
                fclose($target);
            }

            if (is_resource($stream)) {
                fclose($stream);
            }
        } catch (Throwable) {
            // The disk could not give the file: the same outcome as a file that is not there.
            $copied = false;
        }

        if (! $copied || ! hash_equals($checksum, (string) hash_file('sha256', $path))) {
            @unlink($path);

            return null;
        }

        return $path;
    }

    /** @return array{errors: int, warnings: int} */
    private function issueCounts(IssueBag $issues): array
    {
        return ['errors' => count($issues->errors()), 'warnings' => count($issues->warnings())];
    }

    /**
     * Every issue of the run for the operation's context, errors first, capped at `import.max_stored_issues`.
     *
     * @return array{issues: list<array<string, mixed>>, issues_omitted: int}
     */
    private function issueContext(IssueBag $issues): array
    {
        $max = max(1, (int) config('odk-link.import.max_stored_issues', self::DEFAULT_MAX_STORED_ISSUES));
        $all = [...$issues->errors(), ...$issues->warnings()];

        return [
            'issues' => array_map(fn (WorkbookIssue $issue): array => $issue->toArray(), array_slice($all, 0, $max)),
            'issues_omitted' => max(0, count($all) - $max),
        ];
    }
}
