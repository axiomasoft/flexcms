<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Contracts;

use InvalidArgumentException;

/**
 * Immutable remote custody dispatch payload prepared in TX1 before Phase 2 network I/O.
 */
final readonly class RemoteCustodyRequest
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $accountId,
        public ?string $scopeId,
        public string $intentKind,
        public string $idempotencyKey,
        public string $operationId,
        public string $inputDigest,
        public string $canonicalPayloadJson,
        public ?string $traceparent = null,
        public array $metadata = [],
    ) {
        if ($this->accountId === '' || $this->intentKind === '' || $this->idempotencyKey === '' || $this->operationId === '') {
            throw new InvalidArgumentException('RemoteCustodyRequest identity fields must be non-empty.');
        }

        if (preg_match('/\Ajcs-sha256-v1:[0-9a-f]{64}\z/', $this->inputDigest) !== 1) {
            throw new InvalidArgumentException('RemoteCustodyRequest inputDigest must match jcs-sha256-v1:<64hex>.');
        }
    }
}
