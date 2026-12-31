<?php

declare(strict_types=1);

namespace Flex\Publication\Internal;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\PageCache;

final class InMemoryPageCache implements PageCache
{
    /** @var array<string, array<string, mixed>> */
    private array $entries = [];

    public static function buildKey(
        ExecutionContext $scope,
        string $locale,
        int $releaseNo,
        string $releaseDigest,
        string $themeDigest,
        string $documentId,
        string $representation = 'html',
        int $contractVersion = 1,
    ): string {
        return 'pub:'.CanonicalJson::hash([
            $scope->tenantId,
            $scope->appId,
            $scope->installationId,
            $scope->scope->scopeId,
            $scope->restoreEpoch,
            $locale,
            $scope->channel,
            $releaseNo,
            $releaseDigest,
            $themeDigest,
            $documentId,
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
