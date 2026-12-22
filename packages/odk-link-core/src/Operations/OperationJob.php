<?php

namespace Stats4sd\OdkLink\Core\Operations;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Stats4sd\OdkLink\Core\Exceptions\OperationSuperseded;
use Stats4sd\OdkLink\Core\Host\HostConfiguration;
use Stats4sd\OdkLink\Core\Support\ConfiguredModels;
use Throwable;

/**
 * The queued worker of one run. It carries identity, not models, and never retries: a retry is a new
 * operation, and the domain state it finds is what makes it resume.
 *
 * The queue connection's `retry_after` must exceed `$timeout`, or the queue hands the job to a second worker
 * while the first still runs. With one try, the queue fails that second delivery and `failed()` closes a run
 * that is still working. `odk-link:check` warns about it (HostEnvironment::queueProblems()).
 */
abstract class OperationJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    /** Seconds. Below `operations.running_timeout`, so the worker is stopped before its run can be taken over. */
    public int $timeout;

    public function __construct(
        public int $operationId,
        public string $subjectType,
        public int $subjectId,
        public ?int $ownerId,
    ) {
        $this->timeout = self::timeoutSeconds();
        $this->onConnection(config('odk-link.operations.connection'));
        $this->onQueue(config('odk-link.operations.queue'));
    }

    /**
     * The longest a worker may spend on one run: below `operations.running_timeout`, so the worker is stopped
     * before its run can be taken over. The queue check compares `retry_after` with the same number.
     */
    public static function timeoutSeconds(): int
    {
        $runningTimeout = max(1, (int) (config('odk-link.operations.running_timeout') ?? 600));

        return max(1, min($runningTimeout - 1, (int) floor($runningTimeout * 0.9)));
    }

    /** The work of the run. Write results through Operations::write() and finish with Operations::complete(). */
    abstract protected function run(OperationHandle $handle): void;

    /** True for a job that is one of many under a single run (a pull). It joins the run instead of claiming it. */
    protected function shared(): bool
    {
        return false;
    }

    public function handle(Operations $operations): void
    {
        HostConfiguration::assertValid();

        $handle = $this->takeHandle($operations);

        if ($handle === null) {
            return;
        }

        if (OperationSubject::find($this->subjectType, $this->subjectId) === null) {
            $operations->fail($handle, new OperationFailure(OperationFailure::SubjectMissing));

            return;
        }

        if (! $this->ownerIsActive()) {
            $operations->fail($handle, new OperationFailure(OperationFailure::OwnerInactive));

            return;
        }

        try {
            $this->run($handle);
        } catch (OperationSuperseded) {
            $this->logSkipped('The worker of an ODK Link operation was superseded and stopped.');
        } catch (Throwable $exception) {
            Log::error('An ODK Link operation failed.', [
                'operation_id' => $this->operationId,
                'exception_class' => $exception::class,
                'detail' => app(Redactor::class)->exception($exception),
            ]);

            $operations->fail($handle, OperationFailure::fromThrowable($exception));
        }
    }

    /** Called by the queue when the worker was killed (a timeout) or threw outside run(). */
    public function failed(?Throwable $exception): void
    {
        app(Operations::class)->abandon($this->operationId, $exception ?? new RuntimeException('The queue reported the job as failed.'));
    }

    private function takeHandle(Operations $operations): ?OperationHandle
    {
        if (! $this->shared()) {
            $handle = $operations->claim($this->operationId);

            if ($handle === null) {
                $this->logSkipped('An ODK Link operation job found nothing to claim: a duplicate delivery or a stale job.');
            }

            return $handle;
        }

        try {
            return $operations->share($this->operationId);
        } catch (OperationSuperseded) {
            $this->logSkipped('An ODK Link operation job found its run already finished.');

            return null;
        }
    }

    private function ownerIsActive(): bool
    {
        if ($this->ownerId === null) {
            return true;
        }

        $owner = app(ConfiguredModels::class)->formOwnerClass()::query()->find($this->ownerId);

        return $owner !== null && $owner->isActiveOwner();
    }

    private function logSkipped(string $message): void
    {
        Log::info($message, ['operation_id' => $this->operationId, 'job' => static::class]);
    }
}
