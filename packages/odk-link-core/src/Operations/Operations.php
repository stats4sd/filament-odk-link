<?php

namespace Stats4sd\OdkLink\Core\Operations;

use Closure;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as EventDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Stats4sd\OdkLink\Core\Authorization\Access;
use Stats4sd\OdkLink\Core\Authorization\AccessGate;
use Stats4sd\OdkLink\Core\Authorization\Actor;
use Stats4sd\OdkLink\Core\Events\OperationFailed;
use Stats4sd\OdkLink\Core\Exceptions\AccessDenied;
use Stats4sd\OdkLink\Core\Exceptions\OperationAlreadyRunning;
use Stats4sd\OdkLink\Core\Exceptions\OperationDispatchFailed;
use Stats4sd\OdkLink\Core\Exceptions\OperationSuperseded;
use Stats4sd\OdkLink\Core\Exceptions\OwnerArchiving;
use Stats4sd\OdkLink\Core\Exceptions\OwnerInactive;
use Stats4sd\OdkLink\Core\Models\Contracts\Owned;
use Stats4sd\OdkLink\Core\Models\Operation;
use Throwable;

/**
 * One operation per run: the only writer of `odk_operations`.
 *
 * A run is a row. Its lock is the unique key over (subject, `active_lock`), taken by the insert and released
 * by the closing update, so "at most one unfinished run per subject and lock kind" is the database's rule and
 * not a check in PHP. A worker proves it still owns the run with an OperationHandle; every guarded statement
 * carries the same predicate and increments `lock_version`, so a matched row always counts as changed.
 *
 * Rules for callers (C3 onwards):
 *
 * - Time is the application clock, bound as a parameter, never SQL `NOW()`.
 * - Every result write goes through write(); the last one calls complete() inside the same write().
 * - No HTTP call is ever made inside a database transaction. Nothing in this class makes one: call ODK Central
 *   between a checkpoint() and a write(), never inside the callback of write() or the `$within` of start().
 * - `running_timeout` must exceed the longest single step: keep the HTTP timeout below half of it and
 *   checkpoint a loop at least every `running_timeout / 2`.
 */
final class Operations
{
    private const string TABLE = 'odk_operations';

    private const string LOCK_KEY = 'odk_operations_active_lock_unique';

    private const int START_ATTEMPTS = 3;

    private const int LOCK_WAIT_TIMEOUT = 1205;

    private const string TIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private Container $container,
        private AccessGate $gate,
        private Redactor $redactor,
    ) {}

    /**
     * Authorises, then inserts the run and takes its lock in one statement. The job is dispatched after the
     * outermost transaction commits; if that transaction rolls back, the row and the dispatch both vanish.
     *
     * @param  array<string, mixed>  $context
     * @param  (Closure(Operation): ShouldQueue)|null  $job  Built after insert so it can carry the operation id.
     * @param  (Closure(Operation): void)|null  $within  Runs inside the starting transaction.
     *
     * @throws AccessDenied|OwnerInactive|OwnerArchiving|OperationAlreadyRunning|OperationDispatchFailed
     */
    public function start(OperationType $type, Model $subject, Actor $by, array $context = [], ?Closure $job = null, ?Closure $within = null, ?Operation $parent = null): Operation
    {
        [$subjectType, $subjectId] = OperationSubject::of($subject);

        $this->authorizeStart($type, $subject, $by);

        $ownerId = $subject instanceof Owned ? $subject->ownerId() : $subjectId;
        $connection = $this->connection();

        $operation = $connection->transaction(function () use ($type, $subjectType, $subjectId, $ownerId, $by, $context, $within, $parent): Operation {
            $this->refuseWhileOwnerArchives($type, $ownerId, $parent);

            $operation = Operation::query()->findOrFail($this->insertWithLock([
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'owner_id' => $ownerId,
                'parent_id' => $parent?->getKey(),
                'type' => $type->value,
                'lock_kind' => $type->lockKind()->value,
                'active_lock' => $type->lockKind()->value,
                'status' => OperationStatus::Queued->value,
                'requested_by' => $by->platformUser()?->getKey(),
                'context' => json_encode((object) $context, JSON_THROW_ON_ERROR),
                'counts' => '{}',
                'errors' => '[]',
            ]));

            if ($within !== null) {
                $within($operation);
            }

            return $operation;
        });

        if ($job !== null) {
            $connection->afterCommit(fn () => $this->dispatch($operation, $job));
        }

        return $operation;
    }

    /**
     * Takes an exclusive run for one worker. Null means the run is not there to take: it is a duplicate
     * delivery or a stale job, and the worker must exit without writing.
     */
    public function claim(int $operationId): ?OperationHandle
    {
        $now = now();

        return $this->connection()->transaction(function () use ($operationId, $now): ?OperationHandle {
            $claimed = $this->connection()->update(
                'update ' . self::TABLE . " set status = 'running', attempts = attempts + 1, lock_version = lock_version + 1,"
                . ' started_at = coalesce(started_at, ?), heartbeat_at = ?, expires_at = ?, updated_at = ?'
                . " where id = ? and active_lock is not null and (status = 'queued' or expires_at <= ?)",
                [$this->format($now), $this->format($now), $this->runningDeadline($now), $this->format($now), $operationId, $this->format($now)],
            );

            if ($claimed === 0) {
                return null;
            }

            // The row is locked by the update above until this transaction ends, so this is the claimed attempt.
            return new OperationHandle($operationId, (int) $this->connection()->table(self::TABLE)->where('id', $operationId)->value('attempts'));
        });
    }

    /**
     * Joins a run that many small jobs work under. The first job to join moves it to running; every join is a
     * heartbeat. The handle only requires the run to be unfinished.
     *
     * @throws OperationSuperseded when the run has finished
     */
    public function share(int $operationId): OperationHandle
    {
        $now = now();

        $joined = $this->connection()->update(
            'update ' . self::TABLE . " set status = 'running', lock_version = lock_version + 1,"
            . ' started_at = coalesce(started_at, ?), heartbeat_at = ?, expires_at = ?, updated_at = ?'
            . ' where id = ? and active_lock is not null',
            [$this->format($now), $this->format($now), $this->runningDeadline($now), $this->format($now), $operationId],
        );

        if ($joined === 0) {
            throw new OperationSuperseded($operationId);
        }

        return new OperationHandle($operationId, null);
    }

    /**
     * Records progress and extends the takeover deadline, in one compare-and-set update. Call it before each
     * remote change and after each step. A null step keeps the current one; counts and context are merged
     * into what is stored (a null value removes its key).
     *
     * @param  array<string, mixed>  $counts
     * @param  array<string, mixed>  $context
     *
     * @throws OperationSuperseded
     */
    public function checkpoint(OperationHandle $handle, ?string $step = null, array $counts = [], array $context = []): void
    {
        $now = now();
        $assignments = ['heartbeat_at = ?', 'expires_at = ?'];
        $bindings = [$this->format($now), $this->runningDeadline($now)];

        if ($step !== null) {
            $assignments[] = 'step = ?';
            $bindings[] = $step;
        }

        foreach (['counts' => $counts, 'context' => $context] as $column => $values) {
            if ($values !== []) {
                $assignments[] = "{$column} = json_merge_patch({$column}, cast(? as json))";
                $bindings[] = json_encode((object) $values, JSON_THROW_ON_ERROR);
            }
        }

        $this->guardedUpdate($handle, $assignments, $bindings, $now);
    }

    /**
     * Adds to one counter atomically, so many jobs can count without reading.
     *
     * @throws OperationSuperseded
     */
    public function increment(OperationHandle $handle, string $counter, int $by = 1): void
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $counter) !== 1) {
            throw new InvalidArgumentException("An operation counter name may hold letters, digits and underscores only; received [{$counter}].");
        }

        $path = '$."' . $counter . '"';

        $this->guardedUpdate(
            $handle,
            ['counts = json_set(counts, ?, cast(coalesce(json_unquote(json_extract(counts, ?)), 0) as signed) + ?)'],
            [$path, $path, $by],
            now(),
        );
    }

    /**
     * Runs a result write while the worker provably owns the run. The run's row is locked for the length of
     * the transaction, so a takeover's closing update either waits for it or has already won.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     *
     * @param-immediately-invoked-callable $callback
     *
     * @return T
     *
     * @throws OperationSuperseded
     */
    public function write(OperationHandle $handle, Closure $callback): mixed
    {
        return $this->connection()->transaction(function () use ($handle, $callback): mixed {
            [$predicate, $bindings] = $this->ownershipPredicate($handle);

            if ($this->connection()->select('select id from ' . self::TABLE . " where {$predicate} for update", $bindings) === []) {
                throw new OperationSuperseded($handle->operationId);
            }

            return $callback();
        });
    }

    /**
     * Ends the run as succeeded and releases its lock. Call it inside the write() that makes the final domain
     * write: if the worker has been superseded this throws, and that write rolls back with it. The event is
     * dispatched after the completing transaction commits.
     *
     * @param  array<string, mixed>  $counts  Merged into the stored counters.
     *
     * @throws OperationSuperseded
     */
    public function complete(OperationHandle $handle, ?object $event = null, array $counts = []): void
    {
        $now = now();
        $assignments = ["status = 'succeeded'", 'active_lock = null', 'finished_at = ?'];
        $bindings = [$this->format($now)];

        if ($counts !== []) {
            $assignments[] = 'counts = json_merge_patch(counts, cast(? as json))';
            $bindings[] = json_encode((object) $counts, JSON_THROW_ON_ERROR);
        }

        $this->guardedUpdate($handle, $assignments, $bindings, $now);

        if ($event !== null) {
            $this->connection()->afterCommit(fn () => $this->container->make(EventDispatcher::class)->dispatch($event));
        }
    }

    /**
     * Ends the run as failed and releases its lock. Returns false when the handle no longer owns the run:
     * a superseded worker cannot fail its successor.
     */
    public function fail(OperationHandle $handle, OperationFailure $failure): bool
    {
        return $handle->attempt === null
            ? $this->close($handle->operationId, $failure)
            : $this->close($handle->operationId, $failure, ' and attempts = ?', [$handle->attempt]);
    }

    /** Fails the run if it is still unfinished. For a worker that was killed and has no handle left. */
    public function abandon(int $operationId, Throwable $exception): bool
    {
        return $this->close($operationId, OperationFailure::fromThrowable($exception));
    }

    /**
     * Closes every unfinished run past its deadline as failed, `timed_out`. Gives a lost dispatch or a dead
     * worker a terminal outcome even if nobody retries.
     */
    public function closeExpired(): int
    {
        $now = now();
        $closed = 0;

        $expired = $this->connection()->table(self::TABLE)
            ->whereNotNull('active_lock')
            ->where('expires_at', '<=', $this->format($now))
            ->orderBy('id')
            ->pluck('id');

        foreach ($expired as $operationId) {
            if ($this->closeTimedOut((int) $operationId, $now)) {
                $closed++;
            }
        }

        return $closed;
    }

    /** The unfinished run holding the given lock on the subject, expired or not. */
    public function active(Model $subject, LockKind $kind): ?Operation
    {
        [$subjectType, $subjectId] = OperationSubject::of($subject);

        return Operation::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->where('active_lock', $kind->value)
            ->first();
    }

    /** The newest run on the subject, for FormState and the operation screens. */
    public function latest(Model $subject, ?OperationType $type = null): ?Operation
    {
        [$subjectType, $subjectId] = OperationSubject::of($subject);

        return Operation::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->when($type !== null, fn ($query) => $query->where('type', $type->value))
            ->orderByDesc('id')
            ->first();
    }

    /**
     * An archive is asked at platform scope: it is decided for the platform, not by the owner being archived.
     * Every other type is asked about its subject, which also refuses an inactive owner.
     */
    private function authorizeStart(OperationType $type, Model $subject, Actor $by): void
    {
        if ($type === OperationType::Archive) {
            $this->gate->authorize($by, $type->ability(), Access::Change);

            return;
        }

        $this->gate->authorize($by, $type->ability(), Access::Change, $subject);
    }

    /** An unfinished archive of the owner blocks every other start for it, except a run the archive itself starts. */
    private function refuseWhileOwnerArchives(OperationType $type, ?int $ownerId, ?Operation $parent): void
    {
        if ($ownerId === null || $type->lockKind() === LockKind::OwnerArchive) {
            return;
        }

        $archiveId = $this->connection()->table(self::TABLE)
            ->where('subject_type', OperationSubject::OWNER)
            ->where('subject_id', $ownerId)
            ->where('active_lock', LockKind::OwnerArchive->value)
            ->value('id');

        if ($archiveId !== null && (int) $archiveId !== $parent?->getKey()) {
            throw new OwnerArchiving((int) $archiveId);
        }
    }

    /**
     * The insert takes the lock. On a duplicate key the holder is read: a live holder refuses the start, an
     * expired one is closed as timed out and the insert is tried again.
     *
     * MySQL does not abort a transaction on a duplicate-key error or (by default) on a lock-wait timeout, so
     * this works inside a caller's transaction. The holder is read with a locking read: under REPEATABLE READ
     * a plain read could miss a holder that committed after this transaction took its snapshot.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function insertWithLock(array $attributes): int
    {
        $holderId = null;

        try {
            for ($attempt = 1; $attempt <= self::START_ATTEMPTS; $attempt++) {
                $now = now();

                try {
                    return (int) $this->connection()->table(self::TABLE)->insertGetId([
                        ...$attributes,
                        'queued_at' => $this->format($now),
                        'expires_at' => $this->format($now->copy()->addSeconds($this->timeout('queued_timeout', 900))),
                        'created_at' => $this->format($now),
                        'updated_at' => $this->format($now),
                    ]);
                } catch (UniqueConstraintViolationException $exception) {
                    if (! str_contains($exception->getMessage(), self::LOCK_KEY)) {
                        throw $exception;
                    }
                }

                $holder = $this->connection()->table(self::TABLE)
                    ->where('subject_type', $attributes['subject_type'])
                    ->where('subject_id', $attributes['subject_id'])
                    ->where('active_lock', $attributes['active_lock'])
                    ->lockForUpdate()
                    ->first(['id', 'expires_at']);

                if ($holder === null) {
                    continue;
                }

                $holderId = (int) $holder->id;

                if ($holder->expires_at > $this->format($now)) {
                    throw OperationAlreadyRunning::heldBy($holderId);
                }

                $this->closeTimedOut($holderId, $now);
            }
        } catch (QueryException $exception) {
            if (($exception->errorInfo[1] ?? null) !== self::LOCK_WAIT_TIMEOUT) {
                throw $exception;
            }

            throw OperationAlreadyRunning::heldBy($holderId, $exception);
        }

        throw OperationAlreadyRunning::heldBy($holderId);
    }

    /**
     * The closing update of a takeover and of the sweeper. Guarded by the deadline, so of two callers that
     * both saw the row expired, one closes it and the other changes nothing.
     */
    private function closeTimedOut(int $operationId, Carbon $now): bool
    {
        $entry = (new OperationFailure(OperationFailure::TimedOut))->toErrorEntry($this->redactor);

        $closed = $this->connection()->update(
            'update ' . self::TABLE . " set status = 'failed', active_lock = null, finished_at = ?, failure_code = ?,"
            . " cause_key = left(concat(subject_type, ':', subject_id, ':', type, ':', ?), 191),"
            . " errors = json_array_append(errors, '$', cast(? as json)), lock_version = lock_version + 1, updated_at = ?"
            . ' where id = ? and active_lock is not null and expires_at <= ?',
            [$this->format($now), OperationFailure::TimedOut, OperationFailure::TimedOut, json_encode($entry, JSON_THROW_ON_ERROR), $this->format($now), $operationId, $this->format($now)],
        );

        if ($closed === 0) {
            return false;
        }

        $this->announceFailure($operationId);

        return true;
    }

    /**
     * Fails a run that is still unfinished and matches the extra condition.
     *
     * @param  string  $andWhere  Appended to the predicate, starting with ` and`.
     * @param  list<int|string>  $whereBindings
     */
    private function close(int $operationId, OperationFailure $failure, string $andWhere = '', array $whereBindings = []): bool
    {
        $operation = Operation::query()->find($operationId);

        if ($operation === null) {
            return false;
        }

        $now = now();
        $closed = $this->connection()->update(
            'update ' . self::TABLE . " set status = 'failed', active_lock = null, finished_at = ?, failure_code = ?, cause_key = ?,"
            . " errors = json_array_append(errors, '$', cast(? as json)), lock_version = lock_version + 1, updated_at = ?"
            . " where id = ? and active_lock is not null{$andWhere}",
            [
                $this->format($now),
                mb_substr($failure->code, 0, 64),
                $failure->causeKey($operation),
                json_encode($failure->toErrorEntry($this->redactor), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                $this->format($now),
                $operationId,
                ...$whereBindings,
            ],
        );

        if ($closed === 0) {
            return false;
        }

        $this->announceFailure($operationId);

        return true;
    }

    /** OperationFailed is dispatched after commit, so a closing update that rolls back announces nothing. */
    private function announceFailure(int $operationId): void
    {
        $operation = Operation::query()->find($operationId);

        if ($operation !== null) {
            $this->container->make(EventDispatcher::class)->dispatch(OperationFailed::for($operation));
        }
    }

    /**
     * Runs after the outermost commit. A dispatch that throws leaves the run failed and unlocked, so the
     * caller can show a safe message and start again.
     *
     * @param  Closure(Operation): ShouldQueue  $job
     */
    private function dispatch(Operation $operation, Closure $job): void
    {
        try {
            $this->container->make(BusDispatcher::class)->dispatch($job($operation));
        } catch (Throwable $exception) {
            $this->close($operation->id, new OperationFailure(OperationFailure::DispatchFailed, exception: $exception), " and status = 'queued'");

            Log::error('ODK Link could not queue the job of an operation.', [
                'operation_id' => $operation->id,
                'exception_class' => $exception::class,
                'detail' => $this->redactor->exception($exception),
            ]);

            throw new OperationDispatchFailed($operation->id, $exception);
        }
    }

    /**
     * One update with the ownership predicate. Zero rows means the worker has been superseded.
     *
     * @param  list<string>  $assignments
     * @param  list<mixed>  $bindings
     *
     * @throws OperationSuperseded
     */
    private function guardedUpdate(OperationHandle $handle, array $assignments, array $bindings, Carbon $now): void
    {
        [$predicate, $predicateBindings] = $this->ownershipPredicate($handle);

        $updated = $this->connection()->update(
            'update ' . self::TABLE . ' set ' . implode(', ', $assignments) . ", lock_version = lock_version + 1, updated_at = ? where {$predicate}",
            [...$bindings, $this->format($now), ...$predicateBindings],
        );

        if ($updated === 0) {
            throw new OperationSuperseded($handle->operationId);
        }
    }

    /** @return array{0: string, 1: list<int>} */
    private function ownershipPredicate(OperationHandle $handle): array
    {
        if ($handle->attempt === null) {
            return ['id = ? and active_lock is not null', [$handle->operationId]];
        }

        return ['id = ? and active_lock is not null and attempts = ?', [$handle->operationId, $handle->attempt]];
    }

    private function connection(): Connection
    {
        return (new Operation)->getConnection();
    }

    private function format(Carbon $time): string
    {
        return $time->format(self::TIME_FORMAT);
    }

    private function runningDeadline(Carbon $now): string
    {
        return $this->format($now->copy()->addSeconds($this->timeout('running_timeout', 600)));
    }

    /** Read with its default: a host's published `operations` block may predate the key. */
    private function timeout(string $key, int $default): int
    {
        return max(1, (int) (config("odk-link.operations.{$key}") ?? $default));
    }
}
