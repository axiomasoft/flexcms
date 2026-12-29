<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Database;

use Closure;
use Illuminate\Database\Connection;
use Packman\Attributes\Internal;
use PDO;
use Throwable;

/** @internal Applies optional connect, lock, and statement timeouts to PostgreSQL connections. */
#[Internal]
final class SessionTimeouts
{
    /**
     * @param  array<string, mixed>  $route
     * @return array<string, mixed>
     */
    public static function withConnectTimeout(array $route, ?int $connectTimeoutSeconds): array
    {
        if ($connectTimeoutSeconds === null) {
            return $route;
        }

        $options = is_array($route['options'] ?? null) ? $route['options'] : [];
        $options[PDO::ATTR_TIMEOUT] = $connectTimeoutSeconds;
        $route['options'] = $options;

        return $route;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function runOnPdo(
        PDO $pdo,
        ?int $lockTimeoutMs,
        ?int $statementTimeoutMs,
        Closure $work,
        bool $restore = false,
    ): mixed {
        if ($lockTimeoutMs === null && $statementTimeoutMs === null) {
            return $work();
        }

        $previousLock = null;
        $previousStatement = null;

        if ($restore) {
            if ($lockTimeoutMs !== null) {
                $stmt = $pdo->query("SELECT current_setting('lock_timeout')");
                $value = $stmt !== false ? $stmt->fetchColumn() : false;
                $previousLock = is_string($value) ? $value : null;
            }
            if ($statementTimeoutMs !== null) {
                $stmt = $pdo->query("SELECT current_setting('statement_timeout')");
                $value = $stmt !== false ? $stmt->fetchColumn() : false;
                $previousStatement = is_string($value) ? $value : null;
            }
        }

        if ($lockTimeoutMs !== null) {
            $pdo->exec(sprintf("SET lock_timeout = '%dms'", $lockTimeoutMs));
        }
        if ($statementTimeoutMs !== null) {
            $pdo->exec(sprintf("SET statement_timeout = '%dms'", $statementTimeoutMs));
        }

        try {
            return $work();
        } finally {
            if ($restore) {
                try {
                    if ($previousLock !== null) {
                        $stmt = $pdo->prepare("SELECT set_config('lock_timeout', ?, false)");
                        $stmt->execute([$previousLock]);
                    }
                    if ($previousStatement !== null) {
                        $stmt = $pdo->prepare("SELECT set_config('statement_timeout', ?, false)");
                        $stmt->execute([$previousStatement]);
                    }
                } catch (Throwable) {
                    // Best-effort restore when a connection is already severed.
                }
            }
        }
    }

    /**
     * @template T
     *
     * @param  Closure(Connection): T  $work
     * @return T
     */
    public static function runOnConnection(
        Connection $connection,
        ?int $lockTimeoutMs,
        ?int $statementTimeoutMs,
        Closure $work,
        bool $restore = false,
    ): mixed {
        if ($lockTimeoutMs === null && $statementTimeoutMs === null) {
            return $work($connection);
        }

        return self::runOnPdo(
            $connection->getPdo(),
            $lockTimeoutMs,
            $statementTimeoutMs,
            static fn (): mixed => $work($connection),
            restore: $restore,
        );
    }
}
