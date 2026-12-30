<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Operations;

use InvalidArgumentException;

/**
 * Product-neutral compiled operation descriptor consumed by ManifestCompiler and OperationPipeline (S17).
 */
final readonly class CompiledOperationSpec
{
    /** @param array<string, mixed> $entry An operation emitted by ManifestCompiler. */
    public static function fromManifest(array $entry): self
    {
        return new self(
            operationId: $entry['operation_id'], handlerClass: $entry['handler_class'],
            inputClass: $entry['input_class'], outputClass: $entry['output_class'],
            mutation: $entry['mutation'], idempotencyPolicy: $entry['idempotency_policy'],
            hitlPolicy: $entry['hitl_policy'], transactional: $entry['transactional'],
            defaultTimeoutMs: $entry['default_timeout_ms'], summary: $entry['summary'],
            rest: $entry['rest'], wire: $entry['wire'], mcp: $entry['mcp'],
            entitlements: $entry['entitlements'], permissions: $entry['permissions'],
            inputSchema: $entry['input_schema'], outputSchema: $entry['output_schema'],
            contractHash: $entry['contract_hash'],
        );
    }

    /**
     * @param  array<string, mixed>|null  $rest
     * @param  array<string, mixed>|null  $wire
     * @param  array<string, mixed>|null  $mcp
     * @param  list<array<string, mixed>>  $entitlements
     * @param  list<array<string, mixed>>  $permissions
     * @param  array<string, mixed>  $inputSchema
     * @param  array<string, mixed>  $outputSchema
     */
    public function __construct(
        public string $operationId,
        public string $handlerClass,
        public string $inputClass,
        public string $outputClass,
        public bool $mutation,
        public string $idempotencyPolicy,
        public string $hitlPolicy,
        public bool $transactional,
        public int $defaultTimeoutMs,
        public string $summary = '',
        public ?array $rest = null,
        public ?array $wire = null,
        public ?array $mcp = null,
        public array $entitlements = [],
        public array $permissions = [],
        public array $inputSchema = [],
        public array $outputSchema = [],
        public string $contractHash = '',
    ) {
        if (trim($this->operationId) === '') {
            throw new InvalidArgumentException('CompiledOperationSpec operationId must not be empty.');
        }

        if (trim($this->handlerClass) === '') {
            throw new InvalidArgumentException('CompiledOperationSpec handlerClass must not be empty.');
        }

        if ($this->defaultTimeoutMs < 1) {
            throw new InvalidArgumentException('CompiledOperationSpec defaultTimeoutMs must be >= 1.');
        }
    }
}
