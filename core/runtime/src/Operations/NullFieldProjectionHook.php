<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Operations;

/**
 * No-op default implementation of FieldProjectionHook for product-neutral OperationPipeline wiring (S17).
 */
final readonly class NullFieldProjectionHook implements FieldProjectionHook
{
    public function assertInputWritable(CompiledOperationSpec $op, array|object $input, object $ctx): void {}

    public function projectOutput(
        CompiledOperationSpec $op,
        array $payload,
        object $ctx,
        bool $isExportContext = false,
    ): array {
        return $payload;
    }
}
