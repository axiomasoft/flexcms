<?php

declare(strict_types=1);

namespace Flex\Runtime\Operations;

use Flex\Kernel\Scope\ScopeContext;

/**
 * Product-neutral host-injected field policy projection hook for OperationPipeline (S17).
 *
 * Host implementations enforce write eligibility strictly during Tx0 (prior to opening
 * Tx1 or reading target records from persistence) and recursively project outputs after
 * Tx1 commit prior to transport serialization.
 */
interface FieldProjectionHook
{
    /**
     * Validates that every caller-supplied input field is writable for the active principal.
     * Executes strictly in Tx0 before Tx1 opens so restricted fields cannot be probed.
     *
     * @param  array<array-key, mixed>|object  $input
     */
    public function assertInputWritable(CompiledOperationSpec $op, array|object $input, ScopeContext $ctx): void;

    /**
     * Recursively projects an output payload after Tx1 commit and before transport serialization,
     * stripping hidden keys completely and applying server-side masking where required.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    #[\NoDiscard]
    public function projectOutput(
        CompiledOperationSpec $op,
        array $payload,
        ScopeContext $ctx,
        bool $isExportContext = false,
    ): array;
}
