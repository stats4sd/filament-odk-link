<?php

namespace Stats4sd\OdkLink\Core\Tests\Support\Central;

use Closure;
use Stats4sd\OdkLink\Core\Central\WorkbookChecker;
use Stats4sd\OdkLink\Core\Central\WorkbookCheckResult;
use Stats4sd\OdkLink\Core\Central\WorkbookCheckStatus;
use Stats4sd\OdkLink\Core\Imports\Workbook\IssueCode;
use Stats4sd\OdkLink\Core\Models\Template;

/**
 * The scripted workbook checker of the import tests: it answers what the test tells it to, records every call
 * and makes no request. `prepareImports()` installs it, accepting every workbook. The real checker,
 * `Central\CentralWorkbookChecker`, has its own tests against `FakeOdkCentral`.
 */
class FakeCentralWorkbookChecker implements WorkbookChecker
{
    /** @var list<array{template: int, path: string, checksum: string}> */
    public array $calls = [];

    /** @var list<int> The transaction level at each call: the suite's own wrapping level when the caller opened none. */
    public array $levels = [];

    /** Runs while the request is "in flight", before the answer comes back. */
    public ?Closure $during = null;

    public function __construct(public WorkbookCheckResult $result) {}

    /** Binds a checker that is available and accepts every workbook. */
    public static function install(): self
    {
        $checker = new self(new WorkbookCheckResult(WorkbookCheckStatus::Passed));
        app()->instance(WorkbookChecker::class, $checker);

        return $checker;
    }

    public function passingWithWarning(string $message): self
    {
        $this->result = new WorkbookCheckResult(WorkbookCheckStatus::Passed, [
            IssueCode::CentralWarning->issue(params: ['message' => $message, 'code' => '400.16']),
        ]);

        return $this;
    }

    public function rejecting(string $message): self
    {
        $this->result = new WorkbookCheckResult(
            WorkbookCheckStatus::Rejected,
            [IssueCode::CentralError->issue(params: ['message' => $message, 'code' => '400.15'])],
            ['status' => 400, 'code' => '400.15', 'message' => $message],
        );

        return $this;
    }

    public function unavailable(): self
    {
        $this->result = new WorkbookCheckResult(WorkbookCheckStatus::Unavailable, central: ['status' => 503]);

        return $this;
    }

    public function notConfigured(): self
    {
        $this->result = new WorkbookCheckResult(WorkbookCheckStatus::NotConfigured);

        return $this;
    }

    public function check(Template $template, string $workbookPath): WorkbookCheckResult
    {
        $this->calls[] = [
            'template' => (int) $template->getKey(),
            'path' => $workbookPath,
            'checksum' => (string) hash_file('sha256', $workbookPath),
        ];
        $this->levels[] = $template->getConnection()->transactionLevel();

        if ($this->during !== null) {
            ($this->during)();
        }

        return $this->result;
    }
}
