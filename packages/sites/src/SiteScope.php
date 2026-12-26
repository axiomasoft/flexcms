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

    public function equals(self $other): bool
    {
        return $this->installationId === $other->installationId
            && $this->accountId === $other->accountId
            && $this->workspaceId === $other->workspaceId
            && $this->siteId === $other->siteId
            && $this->locale === $other->locale
            && $this->version === $other->version
            && $this->channel === $other->channel
            && $this->attributes === $other->attributes
            && $this->physical->deployment === $other->physical->deployment
            && $this->physical->binding === $other->physical->binding
            && $this->physical->generation === $other->physical->generation
            && $this->physical->incarnation === $other->physical->incarnation
            && $this->physical->restoreEpoch === $other->physical->restoreEpoch
            && $this->physical->mode === $other->physical->mode;
    }

    public function assertSame(SiteKey $key): void
    {
        if (! $this->key()->equals($key)) {
            throw new Denied('hidden', 404);
        }
    }
}
