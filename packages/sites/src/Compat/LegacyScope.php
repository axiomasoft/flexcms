<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Compat;

/**
 * Temporary compatibility alias for CoreX\Access\Enums\Scope.
 * Removed in P04 when packages/sites and packages/publication migrate to AzGuard directly.
 *
 * @deprecated Temporary P03 compatibility shim; removed in P04.
 */
enum LegacyScope: string
{
    case None = 'none';
    case Own = 'own';
    case Dept = 'dept';
    case DeptTree = 'dept_tree';
    case Workspace = 'workspace';
    case Account = 'account';

    public function weight(): int
    {
        return match ($this) {
            self::None => 0,
            self::Own => 1,
            self::Dept => 2,
            self::DeptTree => 3,
            self::Workspace => 4,
            self::Account => 5,
        };
    }
}
