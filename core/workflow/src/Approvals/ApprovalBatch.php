<?php

declare(strict_types=1);

namespace FlexCMS\Workflow\Approvals;

use DateTimeImmutable;

final readonly class ApprovalBatch
{
    /**
     * @param  list<array<string, mixed>>  $items
     */
    public function __construct(
        public string $id,
        public string $installationId,
        public string $scopeType,
        public string $scopeId,
        public string $batchKey,
        public string $status,
        public string $requestedBy,
        public ?string $agentClientId,
        public ?string $decidedBy,
        public ?string $elicitationToken,
        public string $payloadHash,
        public array $items,
        public DateTimeImmutable $expiresAt,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $decidedAt,
    ) {}
}
