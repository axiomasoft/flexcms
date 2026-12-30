<?php

declare(strict_types=1);

namespace FlexCMS\Runtime\Operations;

use InvalidArgumentException;

/**
 * Transport-neutral request handed to OperationPipeline::execute().
 *
 * Boundary identity (tenant, scope, actor, role) is NEVER read from `$rawJsonBody`;
 * the scope resolver derives it from verified transport credentials only (S11).
 *
 * `$deadlineMonotonicNs` is an absolute `hrtime(true)` deadline (never wall-clock time, S03).
 */
final readonly class OperationRequestEnvelope
{
    /**
     * @param  array<string, scalar|null>  $routeParams
     * @param  array<string, mixed>  $queryParams
     * @param  array<string, string|list<string>>  $headers
     */
    public function __construct(
        public OperationChannel $channel,
        public string $rawJsonBody,
        public array $routeParams,
        public array $queryParams,
        public array $headers,
        public string $traceId,
        public int $deadlineMonotonicNs,
        public ?string $idempotencyKey = null,
        public ?string $callerCell = null,
        public ?string $approvalTicket = null,
    ) {
        if (trim($this->traceId) === '') {
            throw new InvalidArgumentException('OperationRequestEnvelope traceId must not be empty.');
        }

        if ($this->idempotencyKey !== null && trim($this->idempotencyKey) === '') {
            throw new InvalidArgumentException('OperationRequestEnvelope idempotencyKey must be null or non-empty.');
        }
    }
}
