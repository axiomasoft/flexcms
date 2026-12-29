<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Database;

use Packman\Attributes\Internal;

/**
 * Technical state of one tenant_pg_resources row. The catalog enforces this list with a CHECK
 * constraint; product, trial or billing states never live here.
 */
#[Internal]
enum ResourceStatus: string
{
    /** Allocated or reserved by a claim; the database may not exist or be verified yet. */
    case Provisioning = 'provisioning';
    /** A verified pooled clone waiting for a claim. */
    case Pending = 'pending';
    /** Claimed and verified; ordinary bindings may open it. */
    case Ready = 'ready';
    /** An export operation owns the resource. */
    case Exporting = 'exporting';
    /** A verified archive exists; the database is still present. */
    case Exported = 'exported';
    /** A delete or compensating drop owns the resource. */
    case Deleting = 'deleting';
    /** The database was dropped; the row is the tombstone. */
    case Deleted = 'deleted';
    /** The state could not be proven; only recovery or reconciliation reopens it. */
    case Quarantined = 'quarantined';
    /** A recovery claimed the resource and is restamping its marker. */
    case Recovering = 'recovering';

    /** Null for a value outside the vocabulary; callers treat it as not admitted (fail closed). */
    public static function ofRow(object $row): ?self
    {
        return self::tryFrom(DbRow::str($row, 'status'));
    }

    /** Only these states may be opened by ordinary (non-maintenance) binding resolution. */
    public function admitsBinding(): bool
    {
        return $this === self::Ready;
    }

    /** States from which an export or delete operation may be registered. */
    public function admitsLifecycle(): bool
    {
        return in_array($this, [self::Ready, self::Exporting, self::Exported], true);
    }

    /**
     * Statuses a resource may move to from this one. This is the contract the catalog trigger
     * `tenant_pg_enforce_resource_transition` enforces; re-writing the same status is always allowed.
     *
     * @return list<self>
     */
    public function next(): array
    {
        return match ($this) {
            self::Provisioning => [self::Pending, self::Ready, self::Deleting, self::Quarantined],
            self::Pending => [self::Provisioning, self::Quarantined],
            self::Ready => [self::Exporting, self::Deleting, self::Quarantined],
            self::Exporting => [self::Exported, self::Deleting, self::Quarantined],
            self::Exported => [self::Exporting, self::Deleting, self::Quarantined],
            self::Deleting => [self::Deleted, self::Quarantined],
            self::Deleted => [self::Recovering, self::Quarantined],
            self::Quarantined => [self::Ready, self::Recovering, self::Exported, self::Deleted],
            self::Recovering => [self::Quarantined],
        };
    }

    public function canMoveTo(self $to): bool
    {
        return $this === $to || in_array($to, $this->next(), true);
    }
}
