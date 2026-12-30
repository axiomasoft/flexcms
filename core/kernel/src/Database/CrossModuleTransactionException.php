<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database;

use RuntimeException;

/**
 * Thrown when a cross-module port is invoked inside an open database transaction without valid allowlisting.
 */
final class CrossModuleTransactionException extends RuntimeException {}
