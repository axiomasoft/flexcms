<?php

declare(strict_types=1);

namespace Flex\Operations\Invocation\Data;

use Flex\Access\Data\AccessDecision;

/**
 * Strongly typed result returned by LocalOperationExecutor::executeRead().
 */
final readonly class LocalReadResult
{
    /** @param array<string, mixed>|null $data */
    public function __construct(
        public AccessDecision $decision,
        public int $status,
        public ?array $data = null,
        public ?string $error = null,
    ) {}

    public function isAllowed(): bool
    {
        return $this->decision->isAllowed();
    }
}
