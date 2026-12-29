<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Internal;

use FlexCMS\Publication\Contracts\PageCache;

final class InMemoryPageCache implements PageCache
{
    /** @var array<string, array<string, mixed>> */
    private array $entries = [];

    public static function buildKey(
        object $scope,
        string $locale,
        int $releaseNo,
        string $releaseDigest,
        string $themeDigest,
        string $documentId,
        string $representation = 'html',
        int $contractVersion = 1,
    ): string {
        $ctx = ScopeContext::from($scope);

        return 'pub:'.CanonicalJson::hash([
            $ctx->physicalKey(),
            $ctx->installationId,
            $ctx->siteId,
            $ctx->restoreEpoch,
            $locale,
            $ctx->channel,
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
