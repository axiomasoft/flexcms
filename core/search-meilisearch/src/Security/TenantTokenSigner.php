<?php

declare(strict_types=1);

namespace FlexCMS\SearchMeilisearch\Security;

use InvalidArgumentException;

/**
 * Generates HS256-signed Meilisearch Tenant Tokens scoped to (scope_id, locale, visibility).
 */
final readonly class TenantTokenSigner
{
    /**
     * @param  list<string>  $allowedVisibilities
     */
    public function sign(
        string $apiKeyUid,
        string $signingSecret,
        string $indexPattern,
        string $scopeId,
        string $locale,
        array $allowedVisibilities = ['public'],
        int $ttlSeconds = 900,
        ?int $now = null,
    ): string {
        if ($apiKeyUid === '' || $signingSecret === '' || $indexPattern === '' || $scopeId === '' || $locale === '') {
            throw new InvalidArgumentException('TenantTokenSigner requires non-empty credentials, index, scopeId, and locale.');
        }
        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('Tenant token TTL must be positive.');
        }

        $header = self::base64UrlEncode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $visibilityFilter = implode(', ', array_map(
            static fn (string $v): string => sprintf('"%s"', addslashes($v)),
            $allowedVisibilities,
        ));
        $filter = sprintf(
            'scope_id = "%s" AND locale = "%s" AND visibility IN [%s]',
            addslashes($scopeId),
            addslashes($locale),
            $visibilityFilter,
        );

        $claims = [
            'apiKeyUid' => $apiKeyUid,
            'searchRules' => [
                $indexPattern => ['filter' => $filter],
            ],
            'exp' => ($now ?? time()) + $ttlSeconds,
        ];
        $payload = self::base64UrlEncode(json_encode($claims, JSON_THROW_ON_ERROR));
        $signature = self::base64UrlEncode(hash_hmac('sha256', "{$header}.{$payload}", $signingSecret, binary: true));

        return "{$header}.{$payload}.{$signature}";
    }

    /**
     * Verifies signature and expiration of a Meilisearch Tenant Token and returns its claims.
     *
     * @return array<string, mixed>
     */
    public function verify(string $token, string $signingSecret, ?int $now = null): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new InvalidArgumentException('Malformed tenant token.');
        }

        [$header, $payload, $signature] = $parts;
        $expected = self::base64UrlEncode(hash_hmac('sha256', "{$header}.{$payload}", $signingSecret, binary: true));
        if (! hash_equals($expected, $signature)) {
            throw new InvalidArgumentException('Invalid tenant token signature.');
        }

        $decoded = json_decode(self::base64UrlDecode($payload), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Invalid tenant token payload.');
        }

        $exp = $decoded['exp'] ?? null;
        if (! is_int($exp) || $exp < ($now ?? time())) {
            throw new InvalidArgumentException('Tenant token expired.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $encoded): string
    {
        $padded = strtr($encoded, '-_', '+/');
        $remainder = strlen($padded) % 4;
        if ($remainder > 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode($padded, strict: true);
        if ($decoded === false) {
            throw new InvalidArgumentException('Invalid base64url segment.');
        }

        return $decoded;
    }
}
