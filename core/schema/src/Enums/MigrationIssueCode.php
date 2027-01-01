<?php

declare(strict_types=1);

namespace Flex\Schema\Enums;

enum MigrationIssueCode: string
{
    case ConcurrentIndexForbidden = 'concurrent_index_forbidden';
    case ConnectionMismatch = 'connection_mismatch';
    case ExplicitTransactionControl = 'explicit_transaction_control';
    case HeavyTableLockForbidden = 'heavy_table_lock_forbidden';
    case IncompatibleDrop = 'incompatible_drop';
    case IncompatibleNotNull = 'incompatible_not_null';
    case IncompatibleRename = 'incompatible_rename';
    case IncompatibleTypeChange = 'incompatible_type_change';
    case NonTransactionalMigration = 'non_transactional_migration';
    case OpaqueSql = 'opaque_sql';
    case UnreadableMigration = 'unreadable_migration';
    case UnsupportedIndexType = 'unsupported_index_type';

    /** Every new diagnostic must explicitly specify whether a reviewed hash can approve it. */
    public function allowsCompatibilityReview(): bool
    {
        return match ($this) {
            self::ConcurrentIndexForbidden, self::ConnectionMismatch, self::ExplicitTransactionControl,
            self::NonTransactionalMigration, self::UnreadableMigration, self::UnsupportedIndexType => false,
            self::HeavyTableLockForbidden, self::IncompatibleDrop, self::IncompatibleNotNull,
            self::IncompatibleRename, self::IncompatibleTypeChange, self::OpaqueSql => true,
        };
    }
}
