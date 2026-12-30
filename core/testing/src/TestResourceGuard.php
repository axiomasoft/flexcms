<?php

declare(strict_types=1);

namespace FlexCMS\Testing;

use Throwable;

final readonly class TestResourceGuard
{
    public function __construct(private TestGuardConfig $config, private DatabaseCatalog $catalog, private ?string $reapingRunId = null) {}

    /** @return array{oid: int, pid: int, kind: string, run: string} */
    public function assertOwnedDestructiveTarget(string $database): array
    {
        $this->config->assertEnvironmentAndHost($this->catalog->host());
        $run = $this->config->runId($this->reapingRunId);
        $kind = $this->config->kind($database, $run);

        try {
            $entry = $this->catalog->ownership($database);
        } catch (Throwable $failure) {
            throw new UnsafeDatabaseTargetException('Could not verify physical PostgreSQL database ownership.', $failure);
        }
        $prefix = $this->config->ownershipTag($run, $kind, 0);
        $prefix = substr($prefix, 0, -1);
        if ($entry === null || $entry['oid'] < 1 || $entry['comment'] === null
            || preg_match('/\A'.preg_quote($prefix, '/').'([1-9][0-9]{0,9})\z/', $entry['comment'], $match) !== 1
            || (int) $match[1] > 2147483647) {
            throw new UnsafeDatabaseTargetException('Database lacks the physical ownership tag for this test run.');
        }

        return ['oid' => $entry['oid'], 'pid' => (int) $match[1], 'kind' => $kind, 'run' => $run];
    }

    public static function assertConfirmed(string $database, ?string $confirmation): void
    {
        if ($database === '' || ! is_string($confirmation) || ! hash_equals($database, $confirmation)) {
            throw new UnsafeDatabaseTargetException('Confirm the exact database name before interactive teardown.');
        }
    }
}
