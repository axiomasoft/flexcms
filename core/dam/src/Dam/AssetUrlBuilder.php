<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Dam;

use FlexCMS\Dam\Data\AssetRecord;
use FlexCMS\Dam\Data\TransformSpec;
use FlexCMS\Dam\Enums\AssetVisibility;
use InvalidArgumentException;

/**
 * Generates SEO-friendly, cache-safe media URLs over core/dam assets (K06, K10):
 * - public:    /media/p/{scope}/{short_id}/v{ver}-{spec_hash}/{slug}-{w}w.{ext}  (0 raw SHA-256)
 * - alias:     /files/{scope}/{slug}.{ext}                                        (NO immutable)
 * - protected: /media/s/{scope}/{short_id}/v{ver}-{spec_hash}/{slug}-{w}w.{ext}  (X-Accel-Redirect)
 * - private:   /media/x/{scope}/{short_id}/{file}                                 (X-Accel-Redirect)
 */
final class AssetUrlBuilder
{
    public function specHash(
        int $width,
        ?int $height,
        string $fit,
        int $quality,
        string $format,
        float $focalX = 0.5,
        float $focalY = 0.5,
    ): string {
        return (new TransformSpec(
            width: $width,
            height: $height,
            fit: $fit,
            format: $format,
            quality: $quality,
            focalX: $focalX,
            focalY: $focalY,
        ))->specHash();
    }

    public function publicUrlForAsset(
        AssetRecord $asset,
        ?TransformSpec $spec = null,
        ?string $scopeHandle = null,
    ): ?string {
        if ($asset->visibility !== AssetVisibility::Public || $asset->isRevoked()) {
            return null;
        }

        $transform = $spec ?? new TransformSpec(
            width: 400,
            height: 400,
            fit: 'cover',
            format: 'webp',
            quality: 80,
            focalX: $asset->focalX,
            focalY: $asset->focalY,
        );

        return $this->publicUrl(
            scopeHandle: $scopeHandle ?? $asset->scopeId,
            shortId: $asset->shortId,
            version: $asset->version,
            specHash: $transform->specHash(),
            slug: $asset->slug,
            width: $transform->width,
            ext: $transform->format,
        );
    }

    public function publicUrl(
        string $scopeHandle,
        string $shortId,
        int $version,
        string $specHash,
        string $slug,
        int $width,
        string $ext,
    ): string {
        $url = sprintf(
            '/media/p/%s/%s/v%d-%s/%s-%dw.%s',
            $this->segment($scopeHandle),
            $this->segment($shortId),
            max(1, $version),
            $this->specSegment($specHash),
            $this->segment($slug),
            max(1, $width),
            $this->extension($ext),
        );

        $this->assertNoRawSha256($url);

        return $url;
    }

    public function publicAliasUrl(string $scopeHandle, string $slug, string $ext): string
    {
        $url = sprintf(
            '/files/%s/%s.%s',
            $this->segment($scopeHandle),
            $this->segment($slug),
            $this->extension($ext),
        );

        $this->assertNoRawSha256($url);

        return $url;
    }

    public function protectedUrl(
        string $scopeHandle,
        string $shortId,
        int $version,
        string $specHash,
        string $slug,
        int $width,
        string $ext,
    ): string {
        $url = sprintf(
            '/media/s/%s/%s/v%d-%s/%s-%dw.%s',
            $this->segment($scopeHandle),
            $this->segment($shortId),
            max(1, $version),
            $this->specSegment($specHash),
            $this->segment($slug),
            max(1, $width),
            $this->extension($ext),
        );

        $this->assertNoRawSha256($url);

        return $url;
    }

    public function privateUrl(string $scopeHandle, string $shortId, string $fileName): string
    {
        $cleanFile = basename(str_replace('\\', '/', $fileName));
        if (in_array($cleanFile, ['', '.', '..'], true)) {
            throw new InvalidArgumentException('Invalid private media filename.');
        }

        $url = sprintf(
            '/media/x/%s/%s/%s',
            $this->segment($scopeHandle),
            $this->segment($shortId),
            $cleanFile,
        );

        $this->assertNoRawSha256($url);

        return $url;
    }

    public function assertNoRawSha256(string $url): void
    {
        if (preg_match('/[0-9a-f]{64}/i', $url) === 1) {
            throw new InvalidArgumentException('Public media URLs must never contain a raw SHA-256 blob digest.');
        }
    }

    private function segment(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '' || str_contains($trimmed, '/') || str_contains($trimmed, '..')) {
            throw new InvalidArgumentException("Invalid URL segment '{$value}'.");
        }

        return $trimmed;
    }

    private function specSegment(string $specHash): string
    {
        $lower = strtolower(trim($specHash));
        if (preg_match('/\A[0-9a-f]{16}\z/D', $lower) !== 1) {
            throw new InvalidArgumentException('spec_hash must be a 16-character lowercase hex string.');
        }

        return $lower;
    }

    private function extension(string $ext): string
    {
        $clean = ltrim(strtolower(trim($ext)), '.');
        if (preg_match('/\A[a-z0-9]{1,8}\z/D', $clean) !== 1) {
            throw new InvalidArgumentException("Invalid media extension '{$ext}'.");
        }

        return $clean;
    }
}
