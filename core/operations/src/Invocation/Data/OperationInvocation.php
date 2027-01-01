<?php

declare(strict_types=1);

namespace Flex\Operations\Invocation\Data;

use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Operations\Bulk\Data\BulkOperationDefinition;
use Flex\Operations\Definition\Data\Operation;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class OperationInvocation
{
    /**
     * @param  array<string, string>  $parameters
     */
    public function __construct(
        public Operation $operation,
        public RequestContext $context,
        public JsonDocument $input,
        public array $parameters,
        public ?string $idempotencyKey,
        public ?string $clientId = null,
        public ?BulkOperationDefinition $bulk = null,
        public ?int $deadlineMonotonicNs = null,
    ) {}

    /** A nested call preserves the absolute deadline it inherited from the caller. */
    public function withDefaultDeadline(int $nowNs): self
    {
        if ($this->deadlineMonotonicNs !== null || $this->operation->defaultTimeoutMs === null) {
            return $this;
        }

        return new self(
            $this->operation, $this->context, $this->input, $this->parameters,
            $this->idempotencyKey, $this->clientId, $this->bulk,
            $nowNs + $this->operation->defaultTimeoutMs * 1_000_000,
        );
    }
}
