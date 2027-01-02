<?php

declare(strict_types=1);

namespace Flex\Forms\Data;

use DateTimeImmutable;

/**
 * Validated input envelope for one idempotent form submission.
 */
final readonly class FormEntry
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public string $handle,
        public array $payload,
        public ?string $idempotencyKey,
        public string $senderHash,
        public ?DateTimeImmutable $submittedAt = null,
    ) {}
}
