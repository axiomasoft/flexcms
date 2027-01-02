<?php

declare(strict_types=1);

namespace Flex\Media\Delivery;

use Flex\Dam\Dam\AssetUrlBuilder;
use Flex\Dam\Data\AssetRecord;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Media\Publication\PreparedPlacement;

/**
 * Generates SEO-friendly, cache-safe media URLs (K06).
 * Delegates directly to `Flex\Dam\Dam\AssetUrlBuilder`.
 */
final readonly class MediaUrlBuilder
{
    private AssetUrlBuilder $builder;

    public function __construct(?AssetUrlBuilder $builder = null)
    {
        $this->builder = $builder ?? new AssetUrlBuilder;
    }

    /** A URL identifies one published use, never a permanent right to read it. */
    public static function placementUrl(ExecutionContext $scope, PreparedPlacement $placement): string
    {
        $identity = json_encode([
            $scope->installationId, $scope->appId, $scope->tenantId, $scope->scope->scopeId,
            $scope->restoreEpoch, $placement->toArray(),
        ], JSON_THROW_ON_ERROR);
        $fingerprint = substr(hash('sha256', $identity), 0, 32);

        return sprintf('/media/placement/%s/v%d-%s.webp', $placement->ref->id, $placement->ref->version, $fingerprint);
    }

    public static function previewUrl(ExecutionContext $scope, AssetRecord $asset): string
    {
        $identity = json_encode([
            $scope->installationId, $scope->appId, $scope->tenantId, $scope->scope->scopeId,
            $scope->restoreEpoch, $asset->id, $asset->version, $asset->sha256,
        ], JSON_THROW_ON_ERROR);

        return sprintf('/media/preview/%s/v%d-%s.webp', $asset->id, $asset->version, substr(hash('sha256', $identity), 0, 32));
    }

    public function specHash(
        int $width,
        ?int $height,
        string $fit,
        int $quality,
        string $format,
        float $focalX = 0.5,
        float $focalY = 0.5,
    ): string {
        return $this->builder->specHash($width, $height, $fit, $quality, $format, $focalX, $focalY);
    }

    public function publicUrl(
        string $siteHandle,
        string $shortId,
        int $version,
        string $specHash,
        string $slug,
        int $width,
        string $ext,
    ): string {
        return $this->builder->publicUrl($siteHandle, $shortId, $version, $specHash, $slug, $width, $ext);
    }

    public function publicAliasUrl(string $siteHandle, string $slug, string $ext): string
    {
        return $this->builder->publicAliasUrl($siteHandle, $slug, $ext);
    }

    public function protectedUrl(
        string $siteHandle,
        string $shortId,
        int $version,
        string $specHash,
        string $slug,
        int $width,
        string $ext,
    ): string {
        return $this->builder->protectedUrl($siteHandle, $shortId, $version, $specHash, $slug, $width, $ext);
    }

    public function privateUrl(string $siteHandle, string $shortId, string $fileName): string
    {
        return $this->builder->privateUrl($siteHandle, $shortId, $fileName);
    }

    public function assertNoRawSha256(string $url): void
    {
        $this->builder->assertNoRawSha256($url);
    }
}
