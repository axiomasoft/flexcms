<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Packman\Attributes\Internal;

/** Origin and RFC 3986 reference resolution helpers for redirect validation during webhook delivery. */
#[Internal]
final class WebhookRedirectUrl
{
    /** scheme://host:port with the default port made explicit, or null for a URL without both. */
    public static function origin(string $url): ?string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? match ($scheme) {
            'https' => 443,
            'http' => 80,
            default => null,
        };

        return $port === null ? null : $scheme.'://'.strtolower($parts['host']).':'.$port;
    }

    /** RFC 3986 section 5.2.2 reference resolution; fragments are never sent and are dropped. */
    public static function resolveReference(string $base, string $reference): ?string
    {
        $baseParts = parse_url($base);
        $refParts = parse_url($reference);

        if (! is_array($baseParts) || ! is_array($refParts) || ! isset($baseParts['scheme'], $baseParts['host'])) {
            return null;
        }

        $authority = static function (array $parts): string {
            $userinfo = isset($parts['user']) ? $parts['user'].(isset($parts['pass']) ? ':'.$parts['pass'] : '').'@' : '';
            $host = $parts['host'];

            return $userinfo.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
        };

        if (isset($refParts['scheme'])) {
            if (! isset($refParts['host'])) {
                return null;
            }

            $scheme = $refParts['scheme'];
            $auth = $authority($refParts);
            $path = self::removeDotSegments($refParts['path'] ?? '');
            $query = $refParts['query'] ?? null;
        } elseif (isset($refParts['host'])) {
            $scheme = $baseParts['scheme'];
            $auth = $authority($refParts);
            $path = self::removeDotSegments($refParts['path'] ?? '');
            $query = $refParts['query'] ?? null;
        } else {
            $scheme = $baseParts['scheme'];
            $auth = $authority($baseParts);
            $refPath = $refParts['path'] ?? '';

            if ($refPath === '') {
                $path = $baseParts['path'] ?? '';
                $query = $refParts['query'] ?? ($baseParts['query'] ?? null);
            } else {
                $query = $refParts['query'] ?? null;

                if (str_starts_with($refPath, '/')) {
                    $path = self::removeDotSegments($refPath);
                } else {
                    $basePath = $baseParts['path'] ?? '';
                    $merged = $basePath === '' ? '/'.$refPath : substr($basePath, 0, (int) strrpos($basePath, '/') + 1).$refPath;
                    $path = self::removeDotSegments($merged);
                }
            }
        }

        return $scheme.'://'.$auth.$path.($query !== null ? '?'.$query : '');
    }

    /** RFC 3986 section 5.2.4 dot-segment normalization. */
    private static function removeDotSegments(string $path): string
    {
        $output = [];
        $segments = explode('/', $path);
        $last = count($segments) - 1;

        foreach ($segments as $index => $segment) {
            if ($segment === '.' || $segment === '..') {
                if ($segment === '..' && count($output) > 1) {
                    array_pop($output);
                }

                if ($index === $last) {
                    $output[] = '';
                }

                continue;
            }

            $output[] = $segment;
        }

        $result = implode('/', $output);

        return str_starts_with($path, '/') && ! str_starts_with($result, '/') ? '/'.$result : $result;
    }
}
