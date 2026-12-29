<?php

declare(strict_types=1);

namespace FlexCMS\Media\Delivery;

use CoreX\Media\Data\TransformSpec;
use InvalidArgumentException;

/**
 * Generates SEO-friendly, cache-safe media URLs (K06):
 * - public:    /media/p/{site}/{short_id}/v{ver}-{spec_hash}/{slug}-{w}w.{ext}  (0 raw SHA-256)
 * - alias:     /files/{site}/{slug}.{ext}                                        (NO immutable)
 * - protected: /media/s/{site}/{short_id}/v{ver}-{spec_hash}/{slug}-{w}w.{ext}  (X-Accel-Redirect)
 * - private:   /media/x/{site}/{short_id}/{file}                                 (X-Accel-Redirect)
 */
final class MediaUrlBuilder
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

    public function publicUrl(
        string $siteHandle,
        string $shortId,
        int $version,
        string $specHash,
        string $slug,
        int $width,
        string $ext,
    ): string {
        $url = sprintf(
            '/media/p/%s/%s/v%d-%s/%s-%dw.%s',
            $this->segment($siteHandle),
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

    public function publicAliasUrl(string $siteHandle, string $slug, string $ext): string
    {
        $url = sprintf(
            '/files/%s/%s.%s',
            $this->segment($siteHandle),
            $this->segment($slug),
            $this->extension($ext),
        );

        $this->assertNoRawSha256($url);

        return $url;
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
        $url = sprintf(
            '/media/s/%s/%s/v%d-%s/%s-%dw.%s',
            $this->segment($siteHandle),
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

    public function privateUrl(string $siteHandle, string $shortId, string $fileName): string
    {
        $cleanFile = basename(str_replace('\\', '/', $fileName));
        if (in_array($cleanFile, ['', '.', '..'], true)) {
            throw new InvalidArgumentException('Invalid private media filename.');
        }

        $url = sprintf(
            '/media/x/%s/%s/%s',
            $this->segment($siteHandle),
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
