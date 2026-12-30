<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Database;

use RuntimeException;

/**
 * Thrown fail-closed when public.tenant_binding does not match the expected ScopeContext identity.
 */
final class TenantBindingMismatchException extends RuntimeException {}
