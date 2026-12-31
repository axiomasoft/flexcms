<?php

declare(strict_types=1);

namespace Flex\Runtime\Operations;

use Flex\Kernel\Scope\ScopeContext;

/**
 * No-op default implementation of FieldProjectionHook for product-neutral OperationPipeline wiring (S17).
 */
final readonly class NullFieldProjectionHook implements FieldProjectionHook
{
    public function assertInputWritable(CompiledOperationSpec $op, array|object $input, ScopeContext $ctx): void {}

    public function projectOutput(
        CompiledOperationSpec $op,
        array $payload,
        ScopeContext $ctx,
        bool $isExportContext = false,
    ): array {
        return $payload;
    }
}
