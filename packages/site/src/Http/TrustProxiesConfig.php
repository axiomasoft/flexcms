<?php

declare(strict_types=1);

namespace FlexCMS\Site\Http;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Request;

/**
 * Reads trusted proxy configuration strictly from `config/trustedproxy.php` (never `env()`).
 */
final readonly class TrustProxiesConfig
{
    public function __construct(
        private ConfigRepository $config,
    ) {}

    /** @return array<int, string>|string|null */
    public function proxies(): array|string|null
    {
        $raw = $this->config->get('trustedproxy.proxies');
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return null;
            }
            if ($trimmed === '*') {
                return '*';
            }

            return array_values(array_filter(array_map('trim', explode(',', $trimmed)), static fn (string $v): bool => $v !== ''));
        }
        if (is_array($raw)) {
            return array_values(array_filter($raw, 'is_string'));
        }

        return null;
    }

    public function headers(): int
    {
        $headers = $this->config->get('trustedproxy.headers');

        return is_int($headers)
            ? $headers
            : (Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO);
    }
}
