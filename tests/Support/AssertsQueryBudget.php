<?php

declare(strict_types=1);

namespace Tests\Support;

use DateTimeInterface;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * Reusable PHPUnit helper for asserting SQL query budgets, N+1 prevention,
 * duplicate-query elimination, and peak memory deltas.
 */
trait AssertsQueryBudget
{
    /**
     * Executes $callback and returns the number of SQL queries executed during it.
     */
    protected function captureQueryCount(callable $callback): int
    {
        $count = 0;
        $active = true;

        DB::listen(static function (QueryExecuted $query) use (&$count, &$active): void {
            if ($active) {
                $count++;
            }
        });

        try {
            $callback();
        } finally {
            $active = false;
        }

        return $count;
    }

    /**
     * Asserts that $callback executes at most $max SQL queries and returns its result.
     */
    protected function assertQueryCountAtMost(int $max, callable $callback, string $message = ''): mixed
    {
        $queries = [];
        $active = true;

        DB::listen(static function (QueryExecuted $query) use (&$queries, &$active): void {
            if ($active) {
                $queries[] = $query->sql;
            }
        });

        try {
            $result = $callback();
        } finally {
            $active = false;
        }

        $actual = count($queries);
        $detail = $message !== ''
            ? $message
            : sprintf('Expected at most %d SQL queries, but %d were executed.', $max, $actual);

        self::assertLessThanOrEqual($max, $actual, $detail."\nQueries:\n- ".implode("\n- ", $queries));

        return $result;
    }

    /**
     * Asserts O(1) query count scaling between a small and a large dataset.
     */
    protected function assertConstantQueryCount(
        callable $small,
        callable $large,
        int $maxDelta = 0,
        string $message = '',
    ): void {
        $smallCount = $this->captureQueryCount($small);
        $largeCount = $this->captureQueryCount($large);
        $delta = abs($largeCount - $smallCount);

        $detail = $message !== ''
            ? $message
            : sprintf(
                'Expected constant query count (small=%d, large=%d, delta=%d, maxDelta=%d).',
                $smallCount,
                $largeCount,
                $delta,
                $maxDelta,
            );

        self::assertLessThanOrEqual($maxDelta, $delta, $detail);
    }

    /**
     * Asserts that $callback executes no duplicate (SQL + bindings) queries and returns its result.
     */
    protected function assertZeroDuplicateQueries(callable $callback, string $message = ''): mixed
    {
        /** @var array<string, array{sql: string, count: int}> $seen */
        $seen = [];
        $active = true;

        DB::listen(static function (QueryExecuted $query) use (&$seen, &$active): void {
            if (! $active) {
                return;
            }

            $fingerprint = $query->sql.'|'.self::normalizeBindingsForFingerprint($query->bindings);
            if (! isset($seen[$fingerprint])) {
                $seen[$fingerprint] = ['sql' => $query->sql, 'count' => 0];
            }
            $seen[$fingerprint]['count']++;
        });

        try {
            $result = $callback();
        } finally {
            $active = false;
        }

        $duplicates = [];
        foreach ($seen as $entry) {
            if ($entry['count'] > 1) {
                $duplicates[] = sprintf('%dx %s', $entry['count'], $entry['sql']);
            }
        }

        $detail = $message !== ''
            ? $message
            : "Duplicate SQL queries detected:\n- ".implode("\n- ", $duplicates);

        self::assertSame([], $duplicates, $detail);

        return $result;
    }

    /**
     * Asserts that running $callback does not raise peak allocated memory by more than $maxBytes.
     */
    protected function assertPeakMemoryDeltaAtMost(int $maxBytes, callable $callback, string $message = ''): mixed
    {
        $before = memory_get_peak_usage(true);
        $result = $callback();
        $after = memory_get_peak_usage(true);
        $delta = max(0, $after - $before);

        $detail = $message !== ''
            ? $message
            : sprintf(
                'Expected peak memory delta <= %d bytes, got %d bytes (before=%d, after=%d).',
                $maxBytes,
                $delta,
                $before,
                $after,
            );

        self::assertLessThanOrEqual($maxBytes, $delta, $detail);

        return $result;
    }

    /** @param array<int|string, mixed> $bindings */
    private static function normalizeBindingsForFingerprint(array $bindings): string
    {
        $normalized = [];
        foreach ($bindings as $key => $value) {
            $normalized[$key] = match (true) {
                $value instanceof DateTimeInterface => $value->format(DateTimeInterface::ATOM),
                is_bool($value) => $value ? '__bool:true' : '__bool:false',
                is_null($value) => '__null',
                is_scalar($value) => $value,
                is_array($value) => $value,
                default => get_debug_type($value),
            };
        }

        try {
            return json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            return serialize($normalized);
        }
    }
}
