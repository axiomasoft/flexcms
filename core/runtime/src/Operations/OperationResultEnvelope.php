<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Operations;

use InvalidArgumentException;

/**
 * Transport-neutral successful operation result produced by OperationPipeline.
 *
 * - REST: `$payload` is the JSON body and `$httpStatus` the success status.
 * - WIRE: `$payload` + `$replayed`; envelope signing happens at the WireProtocol boundary.
 * - MCP: `$mcpResult` carries the `CallToolResult` (`isError: false`).
 */
final readonly class OperationResultEnvelope
{
    /**
     * @param  array<array-key, mixed>  $payload
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $mcpResult
     */
    public function __construct(
        public int $httpStatus,
        public array $payload,
        public array $headers = [],
        public bool $replayed = false,
        public ?array $mcpResult = null,
    ) {
        if ($this->httpStatus < 100 || $this->httpStatus > 599) {
            throw new InvalidArgumentException(sprintf('Invalid operation result HTTP status %d.', $this->httpStatus));
        }
    }

    /**
     * @param  array<array-key, mixed>|null  $payload
     * @param  array<string, mixed>|null  $mcpResult
     */
    #[\NoDiscard]
    public function with(?array $payload = null, ?bool $replayed = null, ?array $mcpResult = null, ?int $httpStatus = null): self
    {
        return new self(
            $httpStatus ?? $this->httpStatus,
            $payload ?? $this->payload,
            $this->headers,
            $replayed ?? $this->replayed,
            $mcpResult ?? $this->mcpResult,
        );
    }
}
