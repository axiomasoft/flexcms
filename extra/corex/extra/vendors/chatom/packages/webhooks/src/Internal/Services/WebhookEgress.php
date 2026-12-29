<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Enums\Internal\SuppressionReason;
use Chatom\Webhooks\Internal\Settings\EgressProfile;
use Packman\Attributes\Internal;

/**
 * HTTPS egress policy. DNS is injected so checks never open a socket themselves.
 * Every non-public address needs an explicit profile; metadata is always denied.
 * A second resolution that differs is treated as rebinding.
 */
#[Internal]
final readonly class WebhookEgress
{
    public function __construct(
        private DnsResolver $dns,
    ) {}

    public function inspect(string $url, EgressProfile $profile): EgressDecision
    {
        $parsed = $this->parse($url);

        if ($parsed instanceof EgressDecision) {
            return $parsed;
        }

        if (in_array($parsed['host'], EgressNetwork::ALWAYS_DENY_HOSTS, true)) {
            return EgressDecision::deny(SuppressionReason::AddressDenied->value);
        }

        $first = $this->classify(host: $parsed['host'], profile: $profile);

        if ($first instanceof EgressDecision) {
            return $first;
        }

        $second = $this->classify(host: $parsed['host'], profile: $profile);

        if ($second instanceof EgressDecision) {
            return $second;
        }

        if ($first !== $second) {
            return EgressDecision::deny(SuppressionReason::RebindingDenied->value);
        }

        $pin = $first[0];
        foreach ($first as $candidate) {
            if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $pin = $candidate;
                break;
            }
        }
        $port = $parsed['port'];
        $authority = str_contains($parsed['host'], ':') ? '['.$parsed['host'].']' : $parsed['host'];
        $normalized = 'https://'.$authority.($port === 443 ? '' : ':'.$port).$parsed['path'];

        return EgressDecision::allow(url: $normalized, host: $parsed['host'], port: $port, pin: $pin);
    }

    /**
     * @return array{host: string, port: int, path: string}|EgressDecision
     */
    private function parse(string $url): array|EgressDecision
    {
        if (preg_match('/[\s\x00-\x1f\x7f\\\\]/', $url) === 1 || stripos($url, '%00') !== false) {
            return EgressDecision::deny(SuppressionReason::UrlAmbiguous->value);
        }

        // Reject userinfo (@) anywhere in the authority segment (before path/query/fragment), while allowing @ in paths/queries.
        $schemePos = strpos($url, '://');
        $afterScheme = $schemePos !== false ? substr($url, $schemePos + 3) : $url;
        $authorityEnd = strcspn($afterScheme, '/?#');
        if (str_contains(substr($afterScheme, 0, $authorityEnd), '@')) {
            return EgressDecision::deny(SuppressionReason::UserinfoDenied->value);
        }

        $parts = parse_url($url);

        if (! is_array($parts)) {
            return EgressDecision::deny(SuppressionReason::UrlAmbiguous->value);
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return EgressDecision::deny(SuppressionReason::UserinfoDenied->value);
        }

        $scheme = isset($parts['scheme']) ? strtolower($parts['scheme']) : '';

        if ($scheme !== 'https') {
            return EgressDecision::deny(SuppressionReason::SchemeDenied->value);
        }

        $rawHost = isset($parts['host']) ? strtolower($parts['host']) : '';
        $host = $this->validatedHost($rawHost);

        if ($host === null) {
            return EgressDecision::deny(SuppressionReason::UrlAmbiguous->value);
        }

        $port = $parts['port'] ?? 443;

        if ($port !== 443) {
            return EgressDecision::deny(SuppressionReason::PortDenied->value);
        }

        $path = ($parts['path'] ?? '/');

        if (isset($parts['query']) && $parts['query'] !== '') {
            $path .= '?'.$parts['query'];
        }

        return ['host' => $host, 'port' => $port, 'path' => $path];
    }

    /**
     * @return list<string>|EgressDecision
     */
    private function classify(string $host, EgressProfile $profile): array|EgressDecision
    {
        $literal = $this->literal($host);
        $addresses = $literal !== null ? [$literal] : $this->dns->resolve($host);
        $addresses = array_values(array_unique($addresses));
        sort($addresses);

        if ($addresses === []) {
            return EgressDecision::deny(SuppressionReason::DnsFailed->value);
        }

        foreach ($addresses as $ip) {
            if (EgressNetwork::alwaysDenied($ip)) {
                return EgressDecision::deny(SuppressionReason::AddressDenied->value);
            }

            if (! EgressNetwork::publicAddress($ip) && ! $this->profileAllows($profile, $host, $ip)) {
                return EgressDecision::deny(SuppressionReason::AddressDenied->value);
            }
        }

        return $addresses;
    }

    private function literal(string $host): ?string
    {
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        return $host;
    }

    private function validatedHost(string $rawHost): ?string
    {
        if ($rawHost === '') {
            return null;
        }

        if (str_starts_with($rawHost, '[') || str_ends_with($rawHost, ']')) {
            if (! str_starts_with($rawHost, '[') || ! str_ends_with($rawHost, ']')) {
                return null;
            }

            $inner = substr($rawHost, 1, -1);

            if ($inner === '' || str_contains($inner, '%') || filter_var($inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return null;
            }

            return $inner;
        }

        if (str_ends_with($rawHost, '.')) {
            return null;
        }

        if (! str_contains($rawHost, '%') && filter_var($rawHost, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $rawHost;
        }

        if (strlen($rawHost) > 253) {
            return null;
        }

        if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $rawHost) !== 1) {
            return null;
        }

        $labels = explode('.', $rawHost);
        $lastLabel = array_last($labels);

        if (preg_match('/^\d+$/', $lastLabel) === 1 || str_starts_with($lastLabel, '0x') || preg_match('/(^|\.)0\d/', $rawHost) === 1) {
            return null;
        }

        return $rawHost;
    }

    private function profileAllows(EgressProfile $profile, string $host, string $ip): bool
    {
        if ($profile->name === 'public' || ($profile->hosts !== [] && ! in_array($host, $profile->hosts, true))) {
            return false;
        }

        return array_any($profile->cidrs, fn (string $cidr): bool => EgressNetwork::contains($cidr, $ip));
    }
}
