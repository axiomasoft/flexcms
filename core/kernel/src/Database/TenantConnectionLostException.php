<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database;

use RuntimeException;

/**
 * Thrown fail-closed when a mid-transaction PDO reconnect or backend PID drift is detected.
 */
final class TenantConnectionLostException extends RuntimeException {}
