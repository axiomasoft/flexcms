<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Enums;

/**
 * Three-tier HTTP response caching classification for published pages:
 *
 * - `ReleaseSnapshot`: strictly static immutable release output (safe for long shared CDN/reverse-proxy cache + ETag).
 * - `LiveTagged`: data-driven catalog/list blocks with no user session, CSRF, or revocable media (short TTL + surrogate cache tags).
 * - `Interactive`: forms/CSRF, cart/checkout, revocable media, closed fields, fallback/error (always `private, no-store`, no ETag).
 */
enum CacheEnvelope: string
{
    case ReleaseSnapshot = 'release_snapshot';
    case LiveTagged = 'live_tagged';
    case Interactive = 'interactive';

    public function cacheControlHeader(): string
    {
        return match ($this) {
            self::ReleaseSnapshot => 'public, max-age=60, stale-while-revalidate=300',
            self::LiveTagged => 'public, max-age=15, stale-while-revalidate=60',
            self::Interactive => 'private, no-store',
        };
    }

    public function allowsSharedCache(): bool
    {
        return $this === self::ReleaseSnapshot;
    }
}
