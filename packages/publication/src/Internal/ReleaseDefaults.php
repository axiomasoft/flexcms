<?php

declare(strict_types=1);

namespace Flex\Publication\Internal;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Exceptions\PublicationException;
use Flex\Render\Data\BlockRegistry;
use Flex\Site\Contracts\SiteDirectory;
use Flex\Site\Exceptions\MisdirectedHostException;
use Flex\Site\Http\ResolveSite;
use Flex\Site\Models\Site;

/**
 * Settings that a change set does not name. A release keeps those of the active one.
 * The first release takes them from the site and from the compiled block registry.
 */
final readonly class ReleaseDefaults
{
    public function __construct(
        private BlockRegistry $registry,
        private SiteDirectory $sites,
        private ResolveSite $hosts,
    ) {}

    public function theme(?Manifest $active): string
    {
        if ($active instanceof Manifest && $active->theme !== '') {
            return $active->theme;
        }

        return isset($this->registry->themes['agency']) ? 'agency' : (string) array_key_first($this->registry->themes);
    }

    public function release(?Manifest $active): string
    {
        return $active instanceof Manifest && $active->release !== '' ? $active->release : $this->registry->releaseId;
    }

    /** @return non-empty-list<string> */
    public function locales(ExecutionContext $scope, ?Manifest $active): array
    {
        $locales = $active instanceof Manifest && $active->supportedLocales !== []
            ? $active->supportedLocales
            : ($this->site($scope)->enabled_locales ?? []);

        return $locales !== [] ? $locales : [$scope->locale];
    }

    public function canonicalDomain(ExecutionContext $scope, ?Manifest $active): string
    {
        if ($active instanceof Manifest && $active->canonicalDomain !== '') {
            return $active->canonicalDomain;
        }
        $site = $this->site($scope);
        try {
            $host = $site instanceof Site ? parse_url($this->hosts->canonicalUrl($site), PHP_URL_HOST) : null;
        } catch (MisdirectedHostException) {
            $host = null;
        }

        return is_string($host) ? $host : throw new PublicationException('canonical_domain_missing', 422, 'Assign an active canonical domain to the site before its first release.');
    }

    private function site(ExecutionContext $scope): ?Site
    {
        return $this->sites->findById($scope->installationId, $scope->scope->scopeId);
    }
}
