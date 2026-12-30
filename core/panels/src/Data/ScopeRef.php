<?php

declare(strict_types=1);

namespace FlexCMS\Panels\Data;

use InvalidArgumentException;

final readonly class ScopeRef
{
    public function __construct(
        public string $scopeType,
        public ?string $tenantId = null,
        public ?string $scopeId = null,
        public ?string $scopeKey = null,
    ) {
        if (trim($scopeType) === '') {
            throw new InvalidArgumentException('ScopeRef scopeType must be non-empty.');
        }
    }

    public static function global(): self
    {
        return new self('global');
    }

    public static function tenant(string $tenantId): self
    {
        if (trim($tenantId) === '') {
            throw new InvalidArgumentException('ScopeRef tenantId must be non-empty.');
        }

        return new self('tenant', tenantId: $tenantId);
    }

    public static function scoped(
        string $scopeType,
        string $tenantId,
        ?string $scopeId = null,
        ?string $scopeKey = null,
    ): self {
        if (trim($tenantId) === '') {
            throw new InvalidArgumentException('ScopeRef tenantId must be non-empty.');
        }

        return new self($scopeType, tenantId: $tenantId, scopeId: $scopeId, scopeKey: $scopeKey);
    }

    /**
     * @return array{0: string, 1: ?string, 2: ?string, 3: ?string}
     */
    public function toCascadeTuple(): array
    {
        return [$this->scopeType, $this->tenantId, $this->scopeId, $this->scopeKey];
    }
}
