<?php

declare(strict_types=1);

namespace Tenant\Postgres\Enums;

use Packman\Attributes\Api;

/** Lifecycle of one provisioning, export, delete or compensation operation as recorded in its receipt. */
#[Api(since: '1.0')]
enum OperationStatus: string
{
    /** Recorded, no physical effect submitted yet. */
    case Accepted = 'accepted';
    /** A physical effect may have been submitted; the original backend may still be running. */
    case Running = 'running';
    /** The effect was observed and published. */
    case Succeeded = 'succeeded';
    /** Cancellation won before (or regardless of) the effect; see the observed effect. */
    case Cancelled = 'cancelled';
    /** The outcome could not be proven; the resource stays quarantined until reconciled. */
    case Unknown = 'unknown';

    /** Final: a retry returns the same receipt. */
    public function isSettled(): bool
    {
        return $this === self::Succeeded || $this === self::Cancelled;
    }

    /** Submitted but unproven: only reconciliation or the original retry may continue it. */
    public function isInFlight(): bool
    {
        return $this === self::Running || $this === self::Unknown;
    }

    /**
     * Statuses an operation row may move to from this one. Settled receipts never change; an unproven
     * one may be resumed, settled or cancelled. Enforced by the `tenant_pg_enforce_operation_transition`
     * trigger on every operation table; re-writing the same status is always allowed.
     *
     * @return list<self>
     */
    public function next(): array
    {
        return match ($this) {
            self::Accepted => [self::Running, self::Cancelled],
            self::Running => [self::Succeeded, self::Cancelled, self::Unknown],
            self::Unknown => [self::Running, self::Succeeded, self::Cancelled],
            self::Succeeded, self::Cancelled => [],
        };
    }

    public function canMoveTo(self $to): bool
    {
        return $this === $to || in_array($to, $this->next(), true);
    }
}
