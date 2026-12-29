<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Lifecycle;

use Packman\Attributes\Internal;
use Tenant\Postgres\Enums\ObservedEffect;
use Tenant\Postgres\Enums\OperationStatus;
use Tenant\Postgres\ExportRef;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\OperationKey;
use Tenant\Postgres\OperationReceipt;
use Tenant\Postgres\OperationRef;

/** @internal Maps catalog operation rows to immutable OperationReceipt values. */
#[Internal]
final class OperationReceiptMapper
{
    public static function fromLifecycleRow(object $row): OperationReceipt
    {
        $kind = DbRow::str($row, 'kind');
        $keyNamespace = DbRow::str($row, 'key_namespace');
        $id = DbRow::str($row, 'id');
        $resourceRef = DbRow::str($row, 'resource_ref');
        $incarnation = DbRow::str($row, 'incarnation');
        $exportRef = $kind === 'export'
            ? new ExportRef(DbRow::str($row, 'export_id'), new OperationRef($keyNamespace, $id, $resourceRef, $incarnation))
            : null;

        return self::fromRow($row, DbRow::bool($row, 'cancel_requested'), $exportRef);
    }

    public static function fromProvisionRow(object $row): OperationReceipt
    {
        return self::fromRow($row, DbRow::bool($row, 'cancel_requested'));
    }

    public static function fromClaimRow(object $row): OperationReceipt
    {
        return self::fromRow($row, false);
    }

    private static function fromRow(object $row, bool $cancelRequested, ?ExportRef $exportRef = null): OperationReceipt
    {
        return new OperationReceipt(
            DbRow::str($row, 'id'),
            DbRow::str($row, 'intent_digest'),
            DbRow::str($row, 'resource_ref'),
            DbRow::str($row, 'incarnation'),
            DbRow::int($row, 'attempt_generation'),
            OperationStatus::from(DbRow::str($row, 'status')),
            DbRow::int($row, 'receipt_version'),
            ObservedEffect::from(DbRow::str($row, 'observed_effect')),
            $cancelRequested,
            new OperationKey(DbRow::str($row, 'key_namespace'), DbRow::str($row, 'operation_key')),
            $exportRef,
        );
    }
}
