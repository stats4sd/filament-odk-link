<?php

namespace Stats4sd\OdkLink\Core\Central;

use Stats4sd\OdkLink\Core\Exceptions\CentralRequestFailed;
use Stats4sd\OdkLink\Core\Exceptions\MissingPrecondition;
use Stats4sd\OdkLink\Core\Exceptions\ProvisioningRefused;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueCode;
use Stats4sd\OdkLink\Core\Imports\Workbook\WorkbookIssue;
use Stats4sd\OdkLink\Core\Models\Template;
use Stats4sd\OdkLink\Core\Operations\Redactor;

/**
 * Asks ODK Central to convert a workbook, on the template's check form: a form in the platform's own project
 * that only ever has a draft, so it never has a version, a submission or an assignment.
 *
 * The upload is sent once and warnings are not waived: ODK Central's answer is the verdict, and nothing needs
 * to exist there afterwards. An answer that is lost is `Unavailable`; the next import reads the form and
 * replaces its draft.
 */
final class CentralWorkbookChecker implements WorkbookChecker
{
    private const string NotValid = '400.15';

    private const string ValidWithWarnings = '400.16';

    public function __construct(
        private ProjectProvisioner $projects,
        private Redactor $redactor,
    ) {}

    public function check(Template $template, string $workbookPath): WorkbookCheckResult
    {
        if (CentralConnection::fromConfig() === null) {
            return new WorkbookCheckResult(WorkbookCheckStatus::NotConfigured);
        }

        try {
            $project = $this->projects->ensure(null);
        } catch (CentralRequestFailed $failed) {
            return new WorkbookCheckResult(WorkbookCheckStatus::Unavailable, central: $failed->central());
        } catch (ProvisioningRefused | MissingPrecondition $refused) {
            return new WorkbookCheckResult(WorkbookCheckStatus::Unavailable, central: ['message' => $this->redactor->redact($refused->getMessage())]);
        }

        $copy = CheckCopy::make($workbookPath, $template->central_form_id);

        try {
            $this->upload((int) $project->central_project_id, $template->central_form_id, $copy);

            return new WorkbookCheckResult(WorkbookCheckStatus::Passed);
        } catch (CentralRequestFailed $failed) {
            return $this->resultOf($failed);
        } finally {
            @unlink($copy);
        }
    }

    /** A form that is there has its draft replaced. One that appears between the read and the write does too. */
    private function upload(int $projectId, string $formId, string $copy): void
    {
        $forms = app(FormsEndpoint::class);

        if ($forms->find($projectId, $formId) !== null) {
            $forms->replaceDraft($projectId, $formId, $copy);

            return;
        }

        try {
            $forms->create($projectId, $copy);
        } catch (CentralRequestFailed $failed) {
            if (! $failed->isAlreadyExists()) {
                throw $failed;
            }

            $forms->replaceDraft($projectId, $formId, $copy);
        }
    }

    private function resultOf(CentralRequestFailed $failed): WorkbookCheckResult
    {
        if ($failed->centralCode === self::ValidWithWarnings) {
            return new WorkbookCheckResult(WorkbookCheckStatus::Passed, array_map(
                fn (string $warning): WorkbookIssue => IssueCode::CentralWarning->issue(params: ['message' => $warning, 'code' => self::ValidWithWarnings]),
                $this->warnings($failed),
            ));
        }

        if ($failed->centralCode === self::NotValid) {
            $message = $this->text($failed->centralDetails['error'] ?? null) ?? $failed->centralMessage ?? '';

            return new WorkbookCheckResult(
                WorkbookCheckStatus::Rejected,
                [IssueCode::CentralError->issue(params: ['message' => $message, 'code' => self::NotValid])],
                [...$failed->central(), 'message' => $message],
            );
        }

        return new WorkbookCheckResult(WorkbookCheckStatus::Unavailable, central: $failed->central());
    }

    /**
     * One sentence per warning. ODK Central groups them as `xlsFormWarnings` (text from the conversion) and
     * `workflowWarnings` (objects with a `reason`); an older answer is a plain list.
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
            $text = is_array($warning)
                ? $this->text($warning['reason'] ?? null) ?? $this->text(json_encode($warning))
                : $this->text($warning);

            if ($text !== null) {
                $warnings[] = $text;
            }
        }

        // ODK Central said there are warnings: the import records that even when it gave no text for one.
        return $warnings === [] ? [$failed->centralMessage ?? ''] : $warnings;
    }

    /** ODK Central's own words, redacted. Null for anything that is not text. */
    private function text(mixed $value): ?string
    {
        if (! is_scalar($value) || trim((string) $value) === '') {
            return null;
        }

        return $this->redactor->redact(trim((string) $value));
    }
}
