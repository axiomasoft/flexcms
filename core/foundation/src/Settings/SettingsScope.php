<?php

declare(strict_types=1);

namespace Flex\Foundation\Settings;

use Packman\Attributes\Api;

/**
 * Target cascade level and scope identifiers for a setting write or override reset.
 */
#[Api(since: '2.0.0')]
final readonly class SettingsScope
{
    public function __construct(
        public string $scopeType,
        public ?string $tenantId = null,
        public ?string $scopeId = null,
        public ?string $scopeKey = null,
    ) {}

    public static function global(): self
    {
        return new self('global');
    }

    public static function tenant(string $tenantId): self
    {
        return new self('tenant', tenantId: $tenantId);
    }

    public static function site(string $tenantId, string $siteId): self
    {
        return new self('site', tenantId: $tenantId, scopeId: $siteId);
    }
}
