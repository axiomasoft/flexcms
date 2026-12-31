<?php

declare(strict_types=1);

namespace Flex\Setup\Contracts;

interface SiteDirectoryPort
{
    public function moduleName(): string;

    /** @return class-string */
    public function moduleClass(): string;

    public function hasCapability(string $capability): bool;

    public function ensureDefaultSite(string $installationId, string $siteId, string $bindingId, string $domain, ?string $accountId = null): void;

    public function verifyDefaultSite(string $domain): bool;
}
