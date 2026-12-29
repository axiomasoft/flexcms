<?php

declare(strict_types=1);

namespace FlexCMS\Media\Delivery;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Vaulter\Media\Content\ImmutableContentIdentity;
use Vaulter\Media\Content\SignedContentUrl;
use Vaulter\Media\Contracts\Cas\DirectContentUrlSigner;

/**
 * Host implementation of Vaulter's DirectContentUrlSigner SPI.
 * Produces HMAC-SHA256 signed URLs bound to ImmutableContentIdentity::fingerprint() and expiration.
 */
final readonly class HostSignedUrlSigner implements DirectContentUrlSigner
{
    public function __construct(
        private string $baseUrl,
        private string $signingKey,
    ) {
        if (strlen($signingKey) < 16) {
            throw new InvalidArgumentException('HostSignedUrlSigner requires a signing key of at least 16 bytes.');
        }
    }

    public function sign(ImmutableContentIdentity $content, DateTimeImmutable $expiresAt): SignedContentUrl
    {
        $base = rtrim($this->baseUrl, '/');
        $fingerprint = $content->fingerprint();
        $exp = $expiresAt->getTimestamp();
        $payload = sprintf('%s|%d|%s', $fingerprint, $exp, $content->storageVersion ?? '');
        $sig = hash_hmac('sha256', $payload, $this->signingKey);

        $url = sprintf(
            '%s/media/signed/%s?exp=%d&sig=%s',
            $base,
            $fingerprint,
            $exp,
            $sig,
        );

        return new SignedContentUrl(
            url: $url,
            expiresAt: $expiresAt,
            contentIdentity: $fingerprint,
            storageVersion: $content->storageVersion,
        );
    }

    public function verify(
        string $url,
        ImmutableContentIdentity $content,
        ?DateTimeImmutable $now = null,
    ): bool {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }
        $path = $parts['path'] ?? '';
        $query = [];
        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
        }

        $fingerprint = $content->fingerprint();
        if ($path !== '/media/signed/'.$fingerprint) {
            return false;
        }

        $exp = isset($query['exp']) && is_string($query['exp']) ? (int) $query['exp'] : 0;
        $sig = isset($query['sig']) && is_string($query['sig']) ? $query['sig'] : '';
        if ($exp <= 0 || $sig === '') {
            return false;
        }

        $current = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        if ($exp < $current->getTimestamp()) {
            return false;
        }

        $payload = sprintf('%s|%d|%s', $fingerprint, $exp, $content->storageVersion ?? '');
        $expected = hash_hmac('sha256', $payload, $this->signingKey);

        return hash_equals($expected, $sig);
    }
}
