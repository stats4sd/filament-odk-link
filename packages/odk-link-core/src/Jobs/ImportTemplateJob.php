<?php

namespace Stats4sd\OdkLink\Core\Jobs;

use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Stats4sd\OdkLink\Core\Central\WorkbookChecker;
use Stats4sd\OdkLink\Core\Central\WorkbookCheckResult;
use Stats4sd\OdkLink\Core\Central\WorkbookCheckStatus;
use Stats4sd\OdkLink\Core\Events\TemplateImportCompleted;
use Stats4sd\OdkLink\Core\Exceptions\ImportRefused;
use Stats4sd\OdkLink\Core\Imports\Template\TemplateImporter;
use Stats4sd\OdkLink\Core\Imports\Template\TemplateImportReport;
use Stats4sd\OdkLink\Core\Imports\Template\WorkbookLoader;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueBag;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueCode;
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
 * exactly as they were. Nothing is deployed, republished or sent to ODK Central for any form.
 */
class ImportTemplateJob extends OperationJob
{
    public const string WorkbookInvalid = 'workbook_invalid';

    public const string RejectedByCentral = 'workbook_rejected_by_central';

    /** Not used until C5 binds the real checker: from then an ODK Central that cannot be asked fails the import. */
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
        $issues->merge($this->issuesOfCheck($check));

        if ($check->status === WorkbookCheckStatus::Rejected) {
            $operations->checkpoint($handle, counts: $this->issueCounts($issues), context: $this->issueContext($issues));
            $operations->fail($handle, new OperationFailure(self::RejectedByCentral, central: $check->central));

            return;
        }

        $centralChecked = $check->status === WorkbookCheckStatus::Passed;
        $operations->checkpoint($handle, 'applying', $this->issueCounts($issues), $this->issueContext($issues));

        try {
            $operations->write($handle, function () use ($operations, $handle, $operation, $template, $revision, $workbook, $issues, $centralChecked): void {
                $report = app(TemplateImporter::class)->apply($template, $revision, $workbook);
                $issues->merge($report->issues());

                $operations->checkpoint($handle, 'applied', context: [
                    ...$this->issueContext($issues),
                    'report' => ['changed' => $report->changed(), 'central_checked' => $centralChecked, 'identical' => false],
                ]);

                $operations->complete(
                    $handle,
                    $this->completed($operation, $template, $revision, $report->changed(), $centralChecked, count($issues->warnings())),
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

    /**
     * What the check adds to the run. Until C5 binds a real checker, a check that did not run is a recorded
     * warning and the import goes on. C5 makes that case a failure with `central_check_unavailable` here.
     *
     * @return list<WorkbookIssue>
     */
    private function issuesOfCheck(WorkbookCheckResult $check): array
    {
        if ($check->status->answered()) {
            return $check->issues;
        }

        return [IssueCode::CentralCheckSkipped->issue(params: ['reason' => $check->status->value])];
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
                'report' => ['changed' => false, 'central_checked' => false, 'identical' => true],
            ]);

            $operations->complete(
                $handle,
                $this->completed($operation, $template, $revision, changed: false, centralChecked: false, warnings: 0),
                [...(new TemplateImportReport)->counts()],
            );
        });
    }

    private function completed(Operation $operation, Template $template, TemplateRevision $revision, bool $changed, bool $centralChecked, int $warnings): TemplateImportCompleted
    {
        return new TemplateImportCompleted(
            templateId: (int) $template->getKey(),
            revisionId: (int) $revision->getKey(),
            revisionNumber: (int) $revision->number,
            operationId: $this->operationId,
            ownerId: $template->ownerId(),
            requestedBy: $operation->requested_by,
            changed: $changed,
            centralChecked: $centralChecked,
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
