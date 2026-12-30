<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Intent;

/**
 * Immutable local custody effect row allocated in TX1 before external network dispatch.
 */
final readonly class CustodyEffectRecord
{
    public function __construct(
        public string $id,
        public string $accountId,
        public ?string $scopeId,
        public string $effectKind,
        public string $idempotencyKey,
        public string $operationId,
        public string $inputDigest,
        public string $status,
        public bool $remoteReplayed = false,
        public ?int $remoteStatus = null,
    ) {}
}
