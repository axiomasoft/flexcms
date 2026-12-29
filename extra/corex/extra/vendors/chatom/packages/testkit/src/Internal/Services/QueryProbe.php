<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Illuminate\Support\Facades\DB;
use Packman\Attributes\Internal;

/**
 * Captures SQL for a QRY-* owner and, on PostgreSQL, records EXPLAIN JSON.
 * SQLite traces are query-count evidence only — never a plan or contention proof.
 */
#[Internal]
final class QueryProbe
{
    /**
     * @param  callable(): mixed  $action
     */
    public static function capture(callable $action): QueryTrace
    {
        $connection = DB::connection();
        $wasLogging = $connection->logging();
        // An enclosing capture owns the log. Slice our window without resetting it.
        $offset = count($connection->getQueryLog());
        if (! $wasLogging) {
            $connection->enableQueryLog();
        }

        try {
            $action();
            $log = array_slice($connection->getQueryLog(), $offset);
        } finally {
            if (! $wasLogging) {
                $connection->disableQueryLog();
                // Clear the entire previously disabled log, including stale entries,
                // even on failure. An active caller's log is never cleared.
                $connection->flushQueryLog();
            }
        }

        $queries = [];

        foreach ($log as $row) {
            $queries[] = [
                'sql' => $row['query'],
                'bindings' => array_values($row['bindings']),
                'time_ms' => (float) ($row['time'] ?? 0),
            ];
        }

        return new QueryTrace($queries);
    }

    /**
     * @param  list<mixed>  $bindings
     * @return array<string, mixed>|null
     */
    public static function explainSelect(string $sql, array $bindings): ?array
    {
        if (DB::getDriverName() !== 'pgsql') {
            return null;
        }

        $rows = DB::select('explain (analyze false, buffers, format json) '.$sql, $bindings);
        $first = $rows[0] ?? null;

        if (! is_object($first)) {
            return null;
        }

        $payload = $first->{'QUERY PLAN'} ?? null;

        if (! is_string($payload)) {
            return null;
        }

        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($payload, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Walk a PostgreSQL JSON plan for Index Scan / Seq Scan node types.
     *
     * @param  array<array-key, mixed>  $plan
     * @return list<string>
     */
    public static function nodeTypes(array $plan): array
    {
        $types = [];
        $stack = [$plan];

        while ($stack !== []) {
            $node = array_pop($stack);

            if (! is_array($node)) {
                continue;
            }

            if (array_is_list($node)) {
                foreach ($node as $child) {
                    $stack[] = $child;
                }

                continue;
            }

            foreach (['Plan', 'Plans', 'InitPlan', 'SubPlan'] as $nested) {
                if (isset($node[$nested]) && is_array($node[$nested])) {
                    $stack[] = $node[$nested];
                }
            }

            if (isset($node['Node Type']) && is_string($node['Node Type'])) {
                $types[] = $node['Node Type'];
            }
        }

        return $types;
    }
}
