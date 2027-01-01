<?php

declare(strict_types=1);

namespace Flex\Site\Http;

use Illuminate\Http\Request;
use Packman\Config\Exceptions\InvalidConfiguration;

final readonly class TrustProxiesConfig
{
    /** @param list<string>|'*'|null $proxies */
    private function __construct(public array|string|null $proxies, public int $headers) {}

    /** @param array<string, mixed> $values */
    public static function fromArray(array $values): self
    {
        $raw = $values['proxies'] ?? null;
        $headers = $values['headers'] ?? (Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO);
        if (! is_int($headers) || $headers < 0) {
            throw InvalidConfiguration::forMessage('trustedproxy.headers must be a non-negative integer mask.');
        }

        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return new self(null, $headers);
        }
        if (is_string($raw) && trim($raw) === '*') {
            return new self('*', $headers);
        }
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (! is_array($raw) || ! array_is_list($raw)) {
            throw InvalidConfiguration::forMessage('trustedproxy.proxies must be an IP list or a wildcard.');
        }

        $proxies = [];
        foreach ($raw as $proxy) {
            if (! is_string($proxy)) {
                throw InvalidConfiguration::forMessage('Every trusted proxy must be a string.');
            }
            $proxy = trim($proxy);
            $parts = explode('/', $proxy, 2);
            $ip = $parts[0];
            $mask = $parts[1] ?? null;
            if (filter_var($ip, FILTER_VALIDATE_IP) === false
                || ($mask !== null && (! ctype_digit($mask) || (int) $mask > (str_contains($ip, ':') ? 128 : 32)))) {
                throw InvalidConfiguration::forMessage('trustedproxy.proxies contains an invalid IP address or CIDR range.');
            }
            $proxies[] = $proxy;
        }

        return new self($proxies, $headers);
    }
}
