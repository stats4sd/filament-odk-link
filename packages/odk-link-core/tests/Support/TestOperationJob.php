<?php

namespace Stats4sd\OdkLink\Core\Tests\Support;

use Closure;
use Stats4sd\OdkLink\Core\Models\Operation;
use Stats4sd\OdkLink\Core\Operations\OperationHandle;
use Stats4sd\OdkLink\Core\Operations\OperationJob;

/**
 * The concrete operation job of the package suite. The package ships none until C3. Its work is set per test;
 * reset() runs before each test that uses it.
 */
class TestOperationJob extends OperationJob
{
    /** @var (Closure(OperationHandle): void)|null */
    public static ?Closure $work = null;

    public static bool $isShared = false;

    /** @var list<OperationHandle> The handle of every run() call, in order. */
    public static array $handles = [];

    public static function reset(): void
    {
        self::$work = null;
        self::$isShared = false;
        self::$handles = [];
    }

    public static function for(Operation $operation): self
    {
        return new self($operation->id, $operation->subject_type, $operation->subject_id, $operation->owner_id);
    }

    protected function run(OperationHandle $handle): void
    {
        self::$handles[] = $handle;

        if (self::$work !== null) {
            (self::$work)($handle);
        }
    }

    protected function shared(): bool
    {
        return self::$isShared;
    }
}
