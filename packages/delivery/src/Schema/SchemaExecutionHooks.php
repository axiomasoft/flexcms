<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Schema;

use Closure;
use Illuminate\Database\Connection;

/**
 * Optional instrumentation hooks for deterministic concurrency and crash-recovery tests.
 * Production invocations pass null (zero overhead, no weakening of invariants).
 */
final readonly class SchemaExecutionHooks
{
    /**
     * @param  ?Closure(Connection, string, int, string):void  $afterLockAcquired  fn(Connection $db, string $groupKey, int $pid, string $xactId)
     * @param  ?Closure(Connection, string, string):void  $afterDdlBeforeJournal  fn(Connection $db, string $groupKey, string $migrationName)
     * @param  ?Closure(Connection, string):void  $beforeCommit  fn(Connection $db, string $groupKey)
     * @param  ?Closure(string):void  $afterCommitBeforeReturn  fn(string $groupKey)
     */
    public function __construct(
        public ?Closure $afterLockAcquired = null,
        public ?Closure $afterDdlBeforeJournal = null,
        public ?Closure $beforeCommit = null,
        public ?Closure $afterCommitBeforeReturn = null,
    ) {}
}
