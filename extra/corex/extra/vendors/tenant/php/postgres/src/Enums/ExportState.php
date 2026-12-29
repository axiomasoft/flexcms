<?php

declare(strict_types=1);

namespace Tenant\Postgres\Enums;

use Packman\Attributes\Api;

/** State of an export as reported by ProvisioningOwner::queryExport(). */
#[Api(since: '1.0')]
enum ExportState: string
{
    case Accepted = 'accepted';
    case Running = 'running';
    /** The archive is verified; ExportReceipt::$manifest is set. */
    case Ready = 'ready';
    /** Cancelled exports never become ready. */
    case Cancelled = 'cancelled';
    /** The outcome is unproven; reconcile the original operation. */
    case Unknown = 'unknown';

    public static function fromOperation(OperationStatus $status): self
    {
        return match ($status) {
            OperationStatus::Accepted => self::Accepted,
            OperationStatus::Running => self::Running,
            OperationStatus::Succeeded => self::Ready,
            OperationStatus::Cancelled => self::Cancelled,
            OperationStatus::Unknown => self::Unknown,
        };
    }
}
