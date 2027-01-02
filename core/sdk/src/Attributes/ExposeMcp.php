<?php

declare(strict_types=1);

namespace Flex\Sdk\Attributes;

use Attribute;
use InvalidArgumentException;

/**
 * Exposes an operation as an MCP tool (`<domain>_<verb>_<noun>`).
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ExposeMcp
{
    public const string NAME_PATTERN = '/^(?!mcp__)[a-z][a-z0-9_]{2,63}$/D';

    /**
     * Omitted values follow the operation: its id, mutation flag and idempotency policy.
     *
     * @throws InvalidArgumentException when the exposure violates the MCP naming contract
     */
    public function __construct(
        public string $description,
        public ?string $name = null,
        public ?bool $readOnlyHint = null,
        public ?bool $destructiveHint = null,
        public ?bool $idempotentHint = null,
        public bool $openWorldHint = false,
        public bool $pinnedDiscovery = false,
        public bool $useOperationId = false,
    ) {
        // A host may publish its canonical operation identifier. In that case
        // the compiler also checks exact equality with the declared operation.
        if ($name !== null && $useOperationId && preg_match(Operation::ID_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException('An operation-backed tool requires a canonical operation id.');
        }
        if ($name !== null && ! $useOperationId && preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'ExposeMcp name "%s" must match ^(?!mcp__)[a-z][a-z0-9_]{2,63}$ (no dots, max 64 chars).',
                $name,
            ));
        }

        if (trim($description) === '') {
            throw new InvalidArgumentException(sprintf('ExposeMcp "%s" requires a non-empty description.', $name ?? 'operation'));
        }

        if ($readOnlyHint === true && $destructiveHint === true) {
            throw new InvalidArgumentException(sprintf(
                'ExposeMcp "%s" cannot be both readOnlyHint and destructiveHint.',
                $name ?? 'operation',
            ));
        }
    }

    public function forOperation(Operation $operation): self
    {
        return new self(
            description: $this->description,
            name: $this->name ?? $operation->id,
            readOnlyHint: $this->readOnlyHint ?? ! $operation->mutation,
            destructiveHint: $this->destructiveHint ?? false,
            idempotentHint: $this->idempotentHint ?? (! $operation->mutation || $operation->idempotency !== IdempotencyPolicy::NONE),
            openWorldHint: $this->openWorldHint,
            pinnedDiscovery: $this->pinnedDiscovery,
            useOperationId: $this->useOperationId || $this->name === null,
        );
    }
}
