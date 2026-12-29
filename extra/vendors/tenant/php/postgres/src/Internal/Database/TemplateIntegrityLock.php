<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Database;

use Illuminate\Database\Connection;
use Packman\Attributes\Internal;
use Tenant\Postgres\Exceptions\ResourceQuarantined;
use Tenant\Postgres\Internal\Recovery\PhysicalFence;

/** @internal */
#[Internal]
final class TemplateIntegrityLock
{
    public function acquire(Connection $connection, string $templateId): void
    {
        $key = self::catalogKey($templateId);
        $alreadyHeld = PhysicalFence::isAdvisoryLockHeld($connection, $key);
        $connection->select(
            query: 'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
            bindings: [$key],
        );
        if (! $alreadyHeld) {
            self::assertTargetIdle($connection, self::targetKey($templateId));
        }
    }

    public function shared(Connection $connection, string $templateId): void
    {
        $key = self::catalogKey($templateId);
        $alreadyHeld = PhysicalFence::isAdvisoryLockHeld($connection, $key);
        $connection->select(
            query: 'SELECT pg_advisory_xact_lock_shared(hashtextextended(?, 0))',
            bindings: [$key],
        );
        if (! $alreadyHeld) {
            self::assertTargetIdle($connection, self::targetKey($templateId));
        }
    }

    public static function catalogKey(string $templateId): string
    {
        return 'tenant-template-integrity:'.$templateId;
    }

    public static function targetKey(string $templateId): string
    {
        // A separate key lets two sessions fence a template in the same database.
        return 'tenant-template-target:'.$templateId;
    }

    public static function assertTargetIdle(Connection $connection, string $key): void
    {
        // Advisory locks are database-local. pg_locks includes the whole server.
        $held = $connection->selectOne(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM pg_locks
                WHERE locktype = 'advisory' AND granted AND pid <> pg_backend_pid() AND objsubid = 1
                    AND classid = ((hashtextextended(?, 0) >> 32) & 4294967295)::oid
                    AND objid = (hashtextextended(?, 0) & 4294967295)::oid
            ) AS held
            SQL, [$key, $key]);
        if (! is_object($held) || ! in_array(DbRow::raw($held, 'held'), [false, 'f', 0], true)) {
            throw new ResourceQuarantined('Template is fenced by another physical backend.');
        }
    }
}
