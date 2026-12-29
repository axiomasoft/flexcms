<?php

declare(strict_types=1);

namespace FlexCMS\Site\Http;

use FlexCMS\Site\Exceptions\InvalidHostException;
use Illuminate\Http\Request;
use Uri\InvalidUriException;
use Uri\Rfc3986\Uri;

final class HostNormalizer
{
    public static function extractAndNormalizeHost(Request $request): string
    {
        $headers = $request->headers->all('host');
        if (count($headers) !== 1 || ! is_string($headers[0] ?? null)) {
            throw new InvalidHostException('Exactly one Host header is required.');
        }

        $raw = $headers[0];
        if (str_contains($raw, ',')) {
            throw new InvalidHostException('Multiple Host values are not allowed.');
        }

        return self::normalizeHost($raw);
    }

    public static function normalizeHost(string $rawHost): string
    {
        $candidate = trim($rawHost);
        if ($candidate === '' || str_contains($candidate, ' ') || str_contains($candidate, '@')
            || str_contains($candidate, '/') || str_contains($candidate, '\\') || str_contains($candidate, '..')) {
            throw new InvalidHostException("Malformed host '{$rawHost}'.");
        }

        try {
            $uri = new Uri('https://'.$candidate);
        } catch (InvalidUriException) {
            throw new InvalidHostException("Malformed host URI '{$rawHost}'.");
        }

        $host = $uri->getHost();
        if ($host === null || $host === '' || str_ends_with($host, '.') || str_contains($host, '..')) {
            throw new InvalidHostException("Invalid host component in '{$rawHost}'.");
        }

        $ascii = idn_to_ascii($host, IDNA_USE_STD3_RULES | IDNA_NONTRANSITIONAL_TO_ASCII);
        if ($ascii === false || $ascii === '' || str_ends_with($ascii, '.')) {
            throw new InvalidHostException("Failed to normalize IDN host '{$rawHost}'.");
        }

        $normalized = strtolower($ascii);
        if (filter_var($normalized, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            && filter_var($normalized, FILTER_VALIDATE_IP) === false) {
            throw new InvalidHostException("Host '{$rawHost}' is not a valid hostname.");
        }

        return $normalized;
    }

    public static function normalizePath(string $rawPath): string
    {
        $path = $rawPath === '' ? '/' : $rawPath;
        if (! str_starts_with($path, '/')) {
            $path = '/'.$path;
        }
        $collapsed = (string) preg_replace('#/+#', '/', $path);
        if ($collapsed !== '/' && str_ends_with($collapsed, '/')) {
            $collapsed = rtrim($collapsed, '/');
        }

        return $collapsed === '' ? '/' : $collapsed;
    }
}
