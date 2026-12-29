<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

use FlexCMS\Sites\Contracts\SiteDirectory;
use Illuminate\Database\ConnectionInterface;

/**
 * Clean, typed facade for resolving sites, inspecting canonical/alias domains,
 * and checking site capabilities.
 */
final readonly class SiteManager
{
    public function __construct(
        private ResolveSite $resolver,
        private SiteDirectory $directory,
        private ?SiteSettingsRepository $settings = null,
    ) {}

    public function resolve(SiteInput $input): SiteScope
    {
        return $this->resolver->handle($input);
    }

    public function resolveByHost(string $host, ?ConnectionInterface $connection = null): ?SiteKey
    {
        $normalized = strtolower(trim($host));
        if ($normalized === '') {
            return null;
        }

        return $this->directory->findActiveSiteKeyByHost($normalized, $connection);
    }

    public function canonicalDomain(SiteScope $scope, ?ConnectionInterface $connection = null): ?string
    {
        return $this->directory->canonicalDomain($scope, $connection);
    }

    /** @return list<string> */
    public function domainHosts(SiteScope $scope, ?ConnectionInterface $connection = null): array
    {
        return $this->directory->domainHosts($scope, $connection);
    }

    public function getSetting(SiteScope $scope, string $key, mixed $default = null): mixed
    {
        return ($this->settings ?? new SiteSettingsRepository)->get($scope, $key, $default);
    }

    /** @return array<string, mixed> */
    public function allSettings(SiteScope $scope): array
    {
        return ($this->settings ?? new SiteSettingsRepository)->all($scope);
    }

    public function setSetting(SiteScope $scope, string $key, mixed $value): void
    {
        ($this->settings ?? new SiteSettingsRepository)->set($scope, $key, $value);
    }
}
