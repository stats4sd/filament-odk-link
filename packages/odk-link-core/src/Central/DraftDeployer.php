<?php

namespace Stats4sd\OdkLink\Core\Central;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use LogicException;
use Stats4sd\OdkLink\Core\Enums\BuildStep;
use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\DeploymentFailed;
use Stats4sd\OdkLink\Core\Exceptions\OperationSuperseded;
use Stats4sd\OdkLink\Core\Forms\Build\AttachmentDelivery;
use Stats4sd\OdkLink\Core\Forms\Build\BuildFiles;
use Stats4sd\OdkLink\Core\Forms\Build\BuildProgress;
use Stats4sd\OdkLink\Core\Models\Form;
use Stats4sd\OdkLink\Core\Models\FormBuild;
use Stats4sd\OdkLink\Core\Models\Project;
use Stats4sd\OdkLink\Core\Operations\OperationHandle;
use Stats4sd\OdkLink\Core\Operations\Operations;
use Stats4sd\OdkLink\Core\Operations\Redactor;
use Symfony\Component\Mime\MimeTypes;
use Throwable;

/**
 * Makes ODK Central's draft of a form be one build: its workbook, its files, and then the schema and the
 * draft token ODK Central gives back.
 *
 * Every part reads ODK Central before it writes and writes only what is missing, so running it again after
 * any failure is the resumption. A draft is recognised as this build's by its version: the workbook's
 * `version` cell is the build's `central_version`. No write is repeated because it failed: after an answer
 * that was lost, ODK Central is read once and the outcome taken from what it holds.
 *
 * It decides nothing about who is asking, and it must not be called inside a database transaction: each
 * record it keeps is one guarded statement between two requests.
 */
class DraftDeployer
{
    private const string NotValid = '400.15';

    private const string ValidWithWarnings = '400.16';

    private const int MaxStoredWarnings = 50;

    public function __construct(
        private BuildProgress $progress,
        private BuildFiles $files,
        private Operations $operations,
        private Redactor $redactor,
    ) {}

    /**
     * @throws DeploymentFailed `form_rejected_by_central` or `attachment_not_supplied`
     * @throws CentralRequestFailed
     * @throws OperationSuperseded
     */
    public function deploy(FormBuild $build, OperationHandle $handle): void
    {
        [$project, $xmlFormId] = $this->target($build);

        $this->operations->checkpoint($handle, 'uploading');
        $this->ensureWorkbook($build, $handle, $project, $xmlFormId);
        $this->progress->reach($build, BuildStep::Uploaded, isset($build->progress['uploaded_at']) ? [] : ['uploaded_at' => now()->toIso8601String()]);

        $this->operations->checkpoint($handle, 'attachments');
        $this->sendAttachments($build, $handle, $project, $xmlFormId);
        $this->progress->reach($build, BuildStep::AttachmentsDone);

        $this->operations->checkpoint($handle, 'reading_schema');
        $this->readBack($build, $project, $xmlFormId);
        $this->progress->reach($build, BuildStep::SchemaRead);
    }

    /**
     * After a publish: ODK Central has no draft any more, so one is made from the published version, which
     * is this build. The files ODK Central did not carry over are sent, and the new draft's token is kept.
     * The operation's step is left to the caller.
     *
     * @throws DeploymentFailed `attachment_not_supplied`
     * @throws CentralRequestFailed
     * @throws OperationSuperseded
     */
    public function restoreAfterPublish(FormBuild $build, OperationHandle $handle): void
    {
        [$project, $xmlFormId] = $this->target($build);

        if ($this->forms()->draft($project, $xmlFormId)?->version !== $build->central_version) {
            $this->operations->checkpoint($handle);
            $this->restoreDraft($build, $project, $xmlFormId);
        }

        $this->sendAttachments($build, $handle, $project, $xmlFormId);
        $this->readBack($build, $project, $xmlFormId);
    }

    /** Step 1: the form exists on ODK Central and its draft is this build's workbook. */
    private function ensureWorkbook(FormBuild $build, OperationHandle $handle, int $project, string $xmlFormId): void
    {
        $form = $this->forms()->find($project, $xmlFormId);

        if ($form === null) {
            try {
                $this->upload($build, $handle, $project, $xmlFormId, create: true);

                return;
            } catch (CentralRequestFailed $failed) {
                if (! $failed->isAlreadyExists()) {
                    throw $failed;
                }

                // The form appeared since the read, or an earlier run's answer was lost. No second create:
                // read it once and go on as for a form that exists.
                $form = $this->forms()->find($project, $xmlFormId) ?? throw $failed;
            }
        }

        if ($this->forms()->draft($project, $xmlFormId)?->version === $build->central_version) {
            return;
        }

        if ($form->publishedVersion() === $build->central_version) {
            // What is live is this build: its draft is a copy of the published version.
            $this->restoreDraft($build, $project, $xmlFormId);

            return;
        }

        $this->upload($build, $handle, $project, $xmlFormId, create: false);
    }

    /**
     * Sends the stored workbook once. A 400.16 means ODK Central stored nothing and says why: its warnings
     * are kept on the operation and the same workbook is sent once more with the warnings waived.
     */
    private function upload(FormBuild $build, OperationHandle $handle, int $project, string $xmlFormId, bool $create): void
    {
        $path = $this->files->localCopy($build);

        try {
            try {
                $this->sendWorkbook($build, $project, $xmlFormId, $path, $create, ignoreWarnings: false);
            } catch (CentralRequestFailed $failed) {
                if ($failed->centralCode !== self::ValidWithWarnings) {
                    throw $failed;
                }

                $this->operations->checkpoint($handle, context: ['central_warnings' => $this->warnings($failed)]);
                $this->sendWorkbook($build, $project, $xmlFormId, $path, $create, ignoreWarnings: true);
            }
        } catch (CentralRequestFailed $failed) {
            throw $failed->centralCode === self::NotValid ? DeploymentFailed::rejectedByCentral($failed) : $failed;
        } finally {
            self::remove($path);
        }
    }

    private function sendWorkbook(FormBuild $build, int $project, string $xmlFormId, string $path, bool $create, bool $ignoreWarnings): void
    {
        $this->reconciled(
            fn () => $create
                ? $this->forms()->create($project, $path, $ignoreWarnings)
                : $this->forms()->replaceDraft($project, $xmlFormId, $path, $ignoreWarnings),
            fn (): bool => $this->forms()->draft($project, $xmlFormId)?->version === $build->central_version,
        );
    }

    private function restoreDraft(FormBuild $build, int $project, string $xmlFormId): void
    {
        $this->reconciled(
            fn () => $this->forms()->restoreDraft($project, $xmlFormId),
            fn (): bool => $this->forms()->draft($project, $xmlFormId)?->version === $build->central_version,
        );
    }

    /**
     * Sends a write once. When its outcome is unknown, ODK Central is read once: if it holds what the write
     * was for, the write happened; otherwise the failure stands and the next run reads again.
     *
     * @param  callable(): mixed  $write
     * @param  callable(): bool  $happened
     */
    private function reconciled(callable $write, callable $happened): void
    {
        try {
            $write();
        } catch (CentralRequestFailed $failed) {
            if (! $failed->outcomeUnknown || ! $happened()) {
                throw $failed;
            }
        }
    }

    /**
     * Step 2: each file of the build that the draft expects is on ODK Central with the build's bytes. A
     * draft that replaced another keeps the files of the one before under the same names, so the MD5 is
     * what sends a changed file again and skips an unchanged one.
     */
    private function sendAttachments(FormBuild $build, OperationHandle $handle, int $project, string $xmlFormId): void
    {
        $expected = [];

        foreach ($this->forms()->draftAttachments($project, $xmlFormId) as $remote) {
            $expected[$remote->name] = $remote;
        }

        $uploads = array_values(array_filter(
            $build->manifest['attachments'] ?? [],
            fn (array $attachment): bool => ($attachment['delivery'] ?? null) === AttachmentDelivery::Upload->value,
        ));

        $wanted = array_values(array_filter($uploads, fn (array $attachment): bool => isset($expected[$attachment['name']])));
        $skipped = array_values(array_map(
            fn (array $attachment): string => (string) $attachment['name'],
            array_filter($uploads, fn (array $attachment): bool => ! isset($expected[$attachment['name']])),
        ));
        $sent = 0;

        foreach ($wanted as $attachment) {
            $name = (string) $attachment['name'];
            $remote = $expected[$name];

            if ($remote->blobExists && $remote->hash === $attachment['md5']) {
                continue;
            }

            $this->operations->checkpoint($handle, counts: ['attachments_total' => count($wanted), 'attachments_sent' => $sent]);
            $this->sendAttachment($build, $project, $xmlFormId, $name, (string) $attachment['md5']);
            $this->progress->reach($build, $build->step, ['attachments' => [$name => ['md5' => $attachment['md5'], 'at' => now()->toIso8601String()]]]);
            $sent++;
        }

        $this->operations->checkpoint($handle, counts: [
            'attachments_total' => count($wanted),
            'attachments_sent' => $sent,
            'attachments_skipped' => count($skipped),
        ]);

        if ($skipped !== [] && ($build->progress['skipped_attachments'] ?? null) !== $skipped) {
            $this->progress->reach($build, $build->step, ['skipped_attachments' => $skipped]);

            Log::info('ODK Central does not expect some files of a form build, so they were not sent.', [
                'build_id' => $build->getKey(),
                'form_id' => $build->form_id,
                'names' => $skipped,
            ]);
        }
    }

    private function sendAttachment(FormBuild $build, int $project, string $xmlFormId, string $name, string $md5): void
    {
        $path = $this->files->localCopy($build, $name);

        try {
            $this->reconciled(
                fn () => $this->forms()->uploadDraftAttachment($project, $xmlFormId, $name, $path, self::contentType($name)),
                fn (): bool => array_any(
                    $this->forms()->draftAttachments($project, $xmlFormId),
                    fn (RemoteAttachment $remote): bool => $remote->name === $name && $remote->blobExists && $remote->hash === $md5,
                ),
            );
        } finally {
            self::remove($path);
        }
    }

    /**
     * Step 3: nothing the draft expects is missing, and the build keeps what ODK Central read from it. The
     * schema is written once. The draft token is read last and kept encrypted: ODK Central issues a new one
     * for the draft it makes after a publication, while a draft that replaces another keeps the one it had.
     */
    private function readBack(FormBuild $build, int $project, string $xmlFormId): void
    {
        $missing = array_values(array_map(
            fn (RemoteAttachment $remote): string => $remote->name,
            array_filter($this->forms()->draftAttachments($project, $xmlFormId), fn (RemoteAttachment $remote): bool => ! $remote->exists),
        ));

        if ($missing !== []) {
            // A draft that cannot load one of its files must not be called deployed.
            throw DeploymentFailed::attachmentsNotSupplied($missing);
        }

        if ($build->schema === null) {
            $this->progress->recordSchema($build, $this->forms()->draftFields($project, $xmlFormId));
        }

        $draft = $this->forms()->draft($project, $xmlFormId);

        if ($draft?->draftToken === null || $draft->version !== $build->central_version) {
            throw CentralRequestFailed::missingKey('form draft', 'draftToken');
        }

        if ($this->storedDraftToken($build) !== $draft->draftToken) {
            $this->progress->reach($build, $build->step, ['draft_token' => Crypt::encryptString($draft->draftToken)]);
        }
    }

    /** The draft token the build holds, or null when it holds none that can be read. */
    private function storedDraftToken(FormBuild $build): ?string
    {
        $stored = $build->progress['draft_token'] ?? null;

        if (! is_string($stored)) {
            return null;
        }

        try {
            return Crypt::decryptString($stored);
        } catch (Throwable) {
            // Written under another application key: the token ODK Central gives now replaces it.
            return null;
        }
    }

    /**
     * ODK Central's warnings as the operation keeps them: one redacted sentence each, capped.
     *
     * @return list<string>
     */
    private function warnings(CentralRequestFailed $failed): array
    {
        $given = $failed->centralDetails['warnings'] ?? [];
        $given = is_array($given) ? $given : [];

        if (! array_is_list($given)) {
            $given = [
                ...(is_array($given['xlsFormWarnings'] ?? null) ? array_values($given['xlsFormWarnings']) : []),
                ...(is_array($given['workflowWarnings'] ?? null) ? array_values($given['workflowWarnings']) : []),
            ];
        }

        $warnings = [];

        foreach ($given as $warning) {
            $text = is_array($warning) ? ($warning['reason'] ?? json_encode($warning)) : $warning;

            if (is_scalar($text) && trim((string) $text) !== '') {
                $warnings[] = mb_substr($this->redactor->redact((string) $text), 0, 500);
            }
        }

        // ODK Central said there are warnings: that is kept even when it gave no text for one.
        $warnings = $warnings === [] ? [$this->redactor->redact($failed->centralMessage ?? '')] : $warnings;

        return array_slice($warnings, 0, self::MaxStoredWarnings);
    }

    /**
     * The owner's project on ODK Central and the form's id there.
     *
     * @return array{0: int, 1: string}
     */
    private function target(FormBuild $build): array
    {
        $form = Form::query()->findOrFail($build->form_id);
        $project = Project::query()->where('owner_key', $form->owner_id)->value('central_project_id');

        if ($project === null) {
            throw new LogicException('A form is sent to ODK Central only once its owner has a project there.');
        }

        return [(int) $project, $form->central_form_id];
    }

    private static function contentType(string $name): string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return $extension === '' ? 'application/octet-stream' : (MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? 'application/octet-stream');
    }

    private static function remove(string $path): void
    {
        if (is_file($path)) {
            unlink($path);
        }
    }

    /** Resolved when a request is about to be made: building the client needs a configured connection. */
    private function forms(): FormsEndpoint
    {
        return app(FormsEndpoint::class);
    }
}
