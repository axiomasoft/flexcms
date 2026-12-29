<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Illuminate\Support\Str;
use Packman\Attributes\Internal;

/** Shared binary address policy for config compilation, delivery and diagnostics. */
#[Internal]
final class EgressNetwork
{
    public const array ALWAYS_DENY_CIDRS = [
        // Special-use, loopback, link-local, documentation and multicast/reserved networks.
        // https://www.iana.org/assignments/iana-ipv4-special-registry/iana-ipv4-special-registry.xhtml
        // https://www.iana.org/assignments/iana-ipv6-special-registry/iana-ipv6-special-registry.xhtml
        '0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '192.0.0.0/24', '192.0.2.0/24',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '::/128', '::1/128', 'fe80::/10', 'ff00::/8', '100::/64', '2001:db8::/32', 'fec0::/10',
        // Special-purpose IPv6 allocations: benchmarking (RFC 5180) and ORCHID / ORCHIDv2 (RFC 4843 / RFC 7343).
        '2001:2::/48', '2001:10::/28', '2001:20::/28',
        // Deny complete transition prefixes: embedded IPv4 must not bypass metadata/private checks.
        // https://www.rfc-editor.org/rfc/rfc6052 (well-known NAT64)
        // https://www.rfc-editor.org/rfc/rfc8215 (local-use translation)
        // https://www.rfc-editor.org/rfc/rfc3056 (6to4)
        // https://www.rfc-editor.org/rfc/rfc2765 (deprecated SIIT)
        '64:ff9b::/96', '64:ff9b:1::/48', '2002::/16', '0:0:0:0:ffff:0:0:0/96',
        // https://www.rfc-editor.org/rfc/rfc4380 (Teredo) and https://www.rfc-editor.org/rfc/rfc3068 (6to4 anycast)
        '2001::/32', '192.88.99.0/24',
        // https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/instancedata-data-retrieval.html
        'fd00:ec2::254/128',
        // https://docs.aws.amazon.com/eks/latest/userguide/pod-identities.html
        'fd00:ec2::23/128',
        // https://docs.cloud.google.com/compute/docs/metadata/querying-metadata
        'fd20:ce::254/128',
        // https://www.alibabacloud.com/help/en/ecs/user-guide/view-instance-metadata/
        '100.100.100.200/32',
        // https://learn.microsoft.com/en-us/azure/virtual-network/what-is-ip-address-168-63-129-16
        '168.63.129.16/32',
        // https://docs.oracle.com/cloud-machine/latest/stcomputecs/ELUSE/GUID-D0905B84-1B6D-4058-BA3D-4F7385B062C1.htm
        '192.0.0.192/32',
    ];

    public const array ALWAYS_DENY_HOSTS = [
        // https://docs.cloud.google.com/compute/docs/metadata/querying-metadata
        'metadata.google.internal', 'metadata.goog',
        // https://cloud.tencent.com/document/product/213/4934
        'metadata.tencentyun.com',
        // https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/ec2-instance-metadata.html
        'instance-data', 'instance-data.ec2.internal',
    ];

    public static function normalize(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $packed = inet_pton($ip);

        if ($packed === false) {
            return null;
        }

        if (strlen($packed) === 16 && (
            Str::startsWith($packed, str_repeat("\0", 10)."\xff\xff")
            || (Str::startsWith($packed, str_repeat("\0", 12))
                && substr($packed, 12) !== str_repeat("\0", 4)
                && substr($packed, 12) !== "\0\0\0\x01")
        )) {
            $packed = substr($packed, 12);
        }

        $normalized = inet_ntop($packed);

        return $normalized === false ? null : $normalized;
    }

    /** @return array{string, int}|null packed network and prefix length */
    private static function network(string $cidr): ?array
    {
        $parts = explode('/', $cidr);

        if (count($parts) !== 2 || preg_match('/^(0|[1-9][0-9]{0,2})$/D', $parts[1]) !== 1
            || filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $packed = inet_pton($parts[0]);

        if ($packed === false) {
            return null;
        }
        $bits = (int) $parts[1];

        if ($bits > strlen($packed) * 8) {
            return null;
        }

        $address = self::normalize($parts[0]);
        $normalized = $address === null ? false : inet_pton($address);

        if ($normalized === false) {
            return null;
        }

        if (strlen($normalized) !== strlen($packed)) {
            if ($bits < 96) {
                return null;
            }

            $bits -= 96;
            $packed = $normalized;
        }

        return [$packed, $bits];
    }

    public static function validCidr(string $cidr): bool
    {
        return self::network($cidr) !== null;
    }

    public static function contains(string $cidr, string $ip): bool
    {
        $network = self::network($cidr);
        $normalized = self::normalize($ip);

        $packed = $normalized === null ? false : inet_pton($normalized);

        return $network !== null && $packed !== false
            && self::samePrefix($packed, $network[0], $network[1]);
    }

    public static function overlapsDeny(string $cidr): bool
    {
        $network = self::network($cidr);

        if ($network === null) {
            return true;
        }

        foreach (self::ALWAYS_DENY_CIDRS as $denied) {
            $other = self::network($denied);

            if ($other !== null && self::samePrefix($network[0], $other[0], min($network[1], $other[1]))) {
                return true;
            }
        }

        return false;
    }

    public static function alwaysDenied(string $ip): bool
    {
        if (self::normalize($ip) === null) {
            return true;
        }

        return array_any(self::ALWAYS_DENY_CIDRS, fn (string $cidr): bool => self::contains($cidr, $ip));
    }

    public static function publicAddress(string $ip): bool
    {
        $ip = self::normalize($ip);

        return $ip !== null && ! self::contains('100.64.0.0/10', $ip)
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private static function samePrefix(string $packed, string $network, int $bits): bool
    {
        if (strlen($packed) !== strlen($network)) {
            return false;
        }

        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;

        if ($bytes > 0 && substr($packed, 0, $bytes) !== substr($network, 0, $bytes)) {
            return false;
        }

        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }
}
