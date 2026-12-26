<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Routes;

use FlexCMS\Publication\Exceptions\PublicationException;
use Illuminate\Routing\Router;
use Normalizer;

/**
 * Normalizes and validates URL paths, CMS segments, canonical encodings,
 * locale detection, and reserved system prefixes (C4 / T11-R1-12).
 */
final class RouteNormalizer
{
    public const int MAX_PATH_BYTES = 1536;

    /** @var list<string> */
    public const array SYSTEM_PREFIXES = [
        'admin',
        'api',
        'auth',
        'preview',
        'media',
        'assets',
        'pages',
        'public-page',
        'robots.txt',
        'sitemap.xml',
    ];

    /**
     * Collects all reserved system prefixes including mounted static Laravel route prefixes (T11-R1-12).
     *
     * @param  list<string>  $extraPrefixes
     * @return list<string>
     */
    public static function collectReservedPrefixes(array $extraPrefixes = []): array
    {
        $prefixes = [...self::SYSTEM_PREFIXES, ...$extraPrefixes];

        if (function_exists('app') && app()->bound('router')) {
            $router = app('router');
            if ($router instanceof Router) {
                foreach ($router->getRoutes()->getRoutes() as $route) {
                    if ($route->isFallback) {
                        continue;
                    }
                    $uri = trim($route->uri(), '/');
                    if ($uri === '' || str_starts_with($uri, '{')) {
                        continue;
                    }
                    $first = strtolower(explode('/', $uri, 2)[0]);
                    if ($first !== '' && ! str_contains($first, '{')) {
                        $prefixes[] = $first;
                    }
                }
            }
        }

        return array_values(array_unique(array_map(
            static fn (string $p): string => trim(strtolower($p), '/'),
            $prefixes,
        )));
    }

    /**
     * Normalizes an incoming raw HTTP path (without query) according to C4 rules.
     *
     * @return array{normalized: string, redirectNeeded: bool, rawPath: string}
     */
    public static function normalizeRequestPath(string $rawUri): array
    {
        $qPos = strpos($rawUri, '?');
        $rawPath = $qPos !== false ? substr($rawUri, 0, $qPos) : $rawUri;

        if ($rawPath === '') {
            $rawPath = '/';
        }
        if ($rawPath[0] !== '/') {
            throw new PublicationException('invalid_path', 400, 'Path must start with /.');
        }

        if (str_contains($rawPath, '\\') || str_contains($rawPath, "\0") || preg_match('/[\x00-\x1f\x7f]/', $rawPath) === 1) {
            throw new PublicationException('invalid_path_control', 400, 'Control character or backslash in path.');
        }

        if (preg_match('/%25(?:2f|5c|00)/i', $rawPath) === 1) {
            throw new PublicationException('double_encoded_separator', 400, 'Double-encoded path separator rejected.');
        }

        if (preg_match('/%(?:2f|5c|00)/i', $rawPath) === 1) {
            throw new PublicationException('encoded_separator', 400, 'Encoded path separator rejected.');
        }

        if (preg_match('/%(?![0-9a-fA-F]{2})/', $rawPath) === 1) {
            throw new PublicationException('invalid_percent_encoding', 400, 'Malformed percent encoding.');
        }

        if ($rawPath === '/') {
            return ['normalized' => '/', 'redirectNeeded' => false, 'rawPath' => '/'];
        }

        $hadTrailingSlash = str_ends_with($rawPath, '/');
        $trimmed = $hadTrailingSlash ? substr($rawPath, 0, -1) : $rawPath;

        if ($trimmed === '' || str_contains($trimmed, '//')) {
            throw new PublicationException('empty_path_segment', 400, 'Empty internal path segment rejected.');
        }

        $rawSegments = explode('/', ltrim($trimmed, '/'));
        $normalizedSegments = [];
        $nfcChanged = false;

        foreach ($rawSegments as $rawSeg) {
            if ($rawSeg === '') {
                throw new PublicationException('empty_path_segment', 400, 'Empty internal path segment rejected.');
            }

            $decoded = rawurldecode($rawSeg);

            if (! mb_check_encoding($decoded, 'UTF-8')) {
                throw new PublicationException('invalid_utf8', 400, 'Invalid UTF-8 sequence in path segment.');
            }
            if (str_contains($decoded, '/') || str_contains($decoded, '\\') || str_contains($decoded, "\0") || preg_match('/[\x00-\x1f\x7f]/', $decoded) === 1) {
                throw new PublicationException('encoded_separator', 400, 'Decoded segment contains forbidden separator or control char.');
            }
            if ($decoded === '.' || $decoded === '..') {
                throw new PublicationException('dot_segment_forbidden', 400, 'Dot segment rejected.');
            }

            $nfc = Normalizer::normalize($decoded, Normalizer::FORM_C);
            if (! is_string($nfc) || $nfc === '') {
                throw new PublicationException('nfc_normalization_failed', 400, 'NFC normalization failed.');
            }
            if ($nfc !== $decoded) {
                $nfcChanged = true;
            }

            $normalizedSegments[] = $nfc;
        }

        $normalized = '/'.implode('/', $normalizedSegments);
        if (strlen($normalized) > self::MAX_PATH_BYTES) {
            throw new PublicationException('path_too_long', 422, 'Normalized path exceeds 1536 bytes B-tree limit.');
        }

        return [
            'normalized' => $normalized,
            'redirectNeeded' => $hadTrailingSlash || $nfcChanged,
            'rawPath' => $rawPath,
        ];
    }

    /**
     * Validates a CMS segment (letters, numbers, hyphen; case preserved; NFC).
     */
    public static function normalizeCmsSegment(string $segment): string
    {
        if ($segment === '') {
            throw new PublicationException('invalid_cms_segment', 422, 'CMS segment cannot be empty.');
        }
        if (! mb_check_encoding($segment, 'UTF-8')) {
            throw new PublicationException('invalid_utf8', 422, 'Invalid UTF-8 in CMS slug.');
        }
        $nfc = Normalizer::normalize($segment, Normalizer::FORM_C);
        if (! is_string($nfc) || $nfc === '') {
            throw new PublicationException('nfc_normalization_failed', 422, 'NFC normalization failed.');
        }
        if (preg_match('/\A[\p{L}\p{N}-]+\z/u', $nfc) !== 1) {
            throw new PublicationException('invalid_cms_segment', 422, "Invalid CMS segment '{$segment}'.");
        }

        return $nfc;
    }

    /**
     * Encodes a normalized NFC path segment-by-segment for canonical Location / HTML URLs.
     */
    public static function encodeCanonicalPath(string $normalizedPath): string
    {
        if ($normalizedPath === '/') {
            return '/';
        }

        return '/'.implode('/', array_map(
            static fn (string $s): string => rawurlencode($s),
            explode('/', ltrim($normalizedPath, '/')),
        ));
    }

    /**
     * Resolves locale from external path BEFORE DB lookup (C4).
     *
     * @param  list<string>  $supportedLocales
     */
    public static function detectLocale(string $normalizedPath, string $defaultLocale, array $supportedLocales = ['ru', 'en']): string
    {
        if ($normalizedPath === '/') {
            return $defaultLocale;
        }
        $first = explode('/', ltrim($normalizedPath, '/'))[0] ?? '';
        if ($first !== '' && $first !== $defaultLocale && in_array($first, $supportedLocales, true)) {
            return $first;
        }

        return $defaultLocale;
    }

    /**
     * Ensures every compiled external path resolves back to its exact declared locale (T11-R1-12).
     *
     * @param  list<string>  $supportedLocales
     */
    public static function assertUnambiguousLocale(
        string $normalizedPath,
        string $entryLocale,
        string $defaultLocale,
        array $supportedLocales,
    ): void {
        $detected = self::detectLocale($normalizedPath, $defaultLocale, $supportedLocales);
        if ($detected !== $entryLocale) {
            throw new PublicationException(
                'ambiguous_locale_path',
                422,
                "Path '{$normalizedPath}' for locale '{$entryLocale}' resolves to locale '{$detected}' on read.",
                [
                    'path' => $normalizedPath,
                    'entryLocale' => $entryLocale,
                    'detectedLocale' => $detected,
                ],
            );
        }
    }

    /**
     * @param  list<string>  $reservedPrefixes
     */
    public static function assertNotSystemPrefix(string $normalizedPath, array $reservedPrefixes): void
    {
        if ($normalizedPath === '/') {
            return;
        }
        $first = strtolower(explode('/', ltrim($normalizedPath, '/'))[0] ?? '');
        if (in_array($first, $reservedPrefixes, true)) {
            throw new PublicationException(
                'reserved_prefix_conflict',
                409,
                "Path '{$normalizedPath}' collides with reserved system prefix '/{$first}'.",
                ['path' => $normalizedPath, 'prefix' => $first],
            );
        }
    }

    /**
     * @param  list<string>  $reservedSubtrees
     */
    public static function assertNotReservedSubtree(string $normalizedPath, array $reservedSubtrees): void
    {
        foreach ($reservedSubtrees as $subtree) {
            if ($normalizedPath === $subtree || str_starts_with($normalizedPath, $subtree.'/')) {
                throw new PublicationException(
                    'reserved_subtree_conflict',
                    409,
                    "CMS path '{$normalizedPath}' collides with reserved catalog subtree '{$subtree}'.",
                    ['path' => $normalizedPath, 'subtree' => $subtree],
                );
            }
        }
    }
}
