<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database;

use RuntimeException;

/**
 * Thrown when any factor of the 4-factor MigrationDownGuard fails (exit code 99).
 */
final class UnsafeMigrationDownException extends RuntimeException {}
