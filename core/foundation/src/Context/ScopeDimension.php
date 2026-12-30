<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Context;

use InvalidArgumentException;

final readonly class ScopeDimension
{
    public function __construct(
        public string $tenantId,
        public string $scopeType,
        public string $scopeId,
    ) {
        if ($tenantId === '' || $scopeType === '' || $scopeId === '') {
            throw new InvalidArgumentException('ScopeDimension tenantId, scopeType, and scopeId must be non-empty strings.');
        }
    }

    /** @return array{tenantId: string, scopeType: string, scopeId: string} */
    public function toArray(): array
    {
        return [
            'tenantId' => $this->tenantId,
            'scopeType' => $this->scopeType,
            'scopeId' => $this->scopeId,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $tenantId = $data['tenantId'] ?? null;
        $scopeType = $data['scopeType'] ?? null;
        $scopeId = $data['scopeId'] ?? null;

        if (! is_string($tenantId) || ! is_string($scopeType) || ! is_string($scopeId)) {
            throw new InvalidArgumentException('ScopeDimension payload requires string tenantId, scopeType, and scopeId.');
        }

        return new self(
            tenantId: $tenantId,
            scopeType: $scopeType,
            scopeId: $scopeId,
        );
    }

    public function equals(self $other): bool
    {
        return $this->tenantId === $other->tenantId
            && $this->scopeType === $other->scopeType
            && $this->scopeId === $other->scopeId;
    }
}
