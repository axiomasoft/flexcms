<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Internal;

use FlexCMS\Publication\Contracts\PageCache;
use FlexCMS\Sites\SiteScope;

final class InMemoryPageCache implements PageCache
{
    /** @var array<string, array<string, mixed>> */
    private array $entries = [];

    public static function buildKey(
        SiteScope $scope,
        string $locale,
        int $generation,
        string $releaseDigest,
        string $themeDigest,
        string $nodeId,
        string $representation = 'html',
        int $contractVersion = 1,
    ): string {
        $physicalScope = sprintf(
            '%s:%s:%d:%s',
            $scope->physical->deploymentId,
            $scope->physical->bindingId,
            $scope->physical->bindingGeneration,
            $scope->physical->accountIncarnation,
        );
        $rawChannel = is_array($scope->channel) ? ($scope->channel['channel'] ?? null) : null;
        $channel = is_string($rawChannel) ? $rawChannel : 'cms';

        return 'pub:'.CanonicalJson::hash([
            $physicalScope,
            $scope->installationId,
            $scope->siteId,
            $scope->physical->restoreEpoch,
            $locale,
            $channel,
            $generation,
            $releaseDigest,
            $themeDigest,
            $nodeId,
            $representation,
            $contractVersion,
        ]);
    }

    public function get(string $key): ?array
    {
        return $this->entries[$key] ?? null;
    }

    public function put(string $key, array $value): void
    {
        $this->entries[$key] = $value;
    }

    public function has(string $key): bool
    {
        return isset($this->entries[$key]);
    }

    public function keys(): array
    {
        return array_keys($this->entries);
    }

    public function clear(): void
    {
        $this->entries = [];
    }
}
