<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

use CoreX\Context\Data\PhysicalBinding;

final readonly class SiteScope
{
    /** @param array<string, mixed> $attributes */
    public function __construct(
        public string $installationId,
        public string $accountId,
        public null $workspaceId,
        public string $siteId,
        public string $locale,
        public PhysicalBinding $physical,
        public int $version,
        public ?array $channel = null,
        public array $attributes = [],
    ) {}

    public function attribute(string $key, mixed $default = null): mixed
    {
        return $this->attributes[$key] ?? $default;
    }

    public function key(): SiteKey
    {
        return new SiteKey($this->installationId, $this->siteId);
    }

    public function assertSame(SiteKey $key): void
    {
        if ($this->key() != $key) {
            throw new Denied('hidden', 404);
        }
    }
}
