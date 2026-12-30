<?php

declare(strict_types=1);

namespace FlexCMS\Media\Delivery;

use FlexCMS\Dam\Dam\AssetUrlBuilder;

/**
 * Generates SEO-friendly, cache-safe media URLs (K06).
 * Delegates directly to `FlexCMS\Dam\Dam\AssetUrlBuilder`.
 */
final class MediaUrlBuilder
{
    private readonly AssetUrlBuilder $builder;

    public function __construct(?AssetUrlBuilder $builder = null)
    {
        $this->builder = $builder ?? new AssetUrlBuilder;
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
