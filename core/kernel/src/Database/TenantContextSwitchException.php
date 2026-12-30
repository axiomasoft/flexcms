<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database;

use LogicException;

/**
 * Thrown when attempting to switch tenant/scope/role or isolation inside an open TenantSqlTransaction,
 * or entering TenantSqlTransaction inside an unmanaged open transaction.
 */
final class TenantContextSwitchException extends LogicException {}
