<?php

declare(strict_types=1);

namespace Chatom\Testkit\Internal\Services;

use Chatom\Testkit\Exceptions\SharedConnectionDetectedException;
use Chatom\Testkit\Internal\Support\StoredValue;
use Packman\Attributes\Internal;
use PDO;

/**
 * A freshly constructed non-persistent PDO. Repeated Laravel connection lookups
 * are not this: they may reuse one physical session.
 */
#[Internal]
final readonly class PhysicalConnection
{
    private PDO $pdo;

    /**
     * @param  array<string, mixed>  $config
     */
    public function __construct(array $config)
    {
        $this->pdo = TestDatabaseGuard::connect($config);
        $this->pdo->exec("set application_name = 'chatom-harness-physical'");
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function backendPid(): int
    {
        return StoredValue::integer(PdoQuery::run($this->pdo, 'select pg_backend_pid()')->fetchColumn());
    }

    public static function assertIndependentBackendPids(int ...$pids): void
    {
        if (count($pids) < 2) {
            throw new SharedConnectionDetectedException('Need at least two backend PIDs to prove independent sessions.');
        }

        if (count(array_unique($pids)) !== count($pids)) {
            throw new SharedConnectionDetectedException(
                'Shared PostgreSQL backend PID detected ('.implode(', ', $pids).'); this is not independent-session concurrency.',
            );
        }
    }
}
