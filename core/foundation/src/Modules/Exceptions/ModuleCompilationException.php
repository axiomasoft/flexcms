<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Modules\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Fail-fast compile-time error thrown during offline module graph resolution or conflict detection.
 */
final class ModuleCompilationException extends RuntimeException
{
    public const string CYCLE_DETECTED = 'module_cycle_detected';

    public const string VERSION_MISMATCH = 'module_version_mismatch';

    public const string MISSING_DEPENDENCY = 'module_missing_dependency';

    public const string TABLE_PREFIX_COLLISION = 'table_prefix_collision';

    public const string TABLE_NAME_COLLISION = 'table_name_collision';

    public const string ROUTE_COLLISION = 'route_collision';

    public const string BLOCK_KEY_COLLISION = 'block_key_collision';

    public const string SINGLE_SLOT_CONFLICT = 'single_slot_conflict';

    public const string OPERATION_ID_COLLISION = 'operation_id_collision';

    public const string CLOSURE_IN_MANIFEST = 'closure_in_manifest';

    public const string DUPLICATE_MODULE = 'duplicate_module';

    /** @param array<string, mixed> $context */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $context = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct("[{$errorCode}] {$message}", 0, $previous);
    }
}
