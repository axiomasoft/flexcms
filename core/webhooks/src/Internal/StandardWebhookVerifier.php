<?php

declare(strict_types=1);

namespace FlexCMS\Webhooks\Internal;

use InvalidArgumentException;

/**
 * Standard Webhooks HMAC-SHA256 signature verifier with replay timestamp window enforcement.
 */
final readonly class StandardWebhookVerifier
{
    private const string SECRET_PREFIX = 'whsec_';

    public function __construct(
        private int $toleranceSeconds = 300,
    ) {}

    public function verify(
        string $deliveryId,
        int $timestamp,
        string $rawBody,
        string $signatureHeader,
        string $secret,
        ?int $now = null,
    ): bool {
        $currentTime = $now ?? time();
        if (abs($currentTime - $timestamp) > $this->toleranceSeconds) {
            return false;
        }

        $keyBytes = $this->decodeSecret($secret);
        $signedContent = "{$deliveryId}.{$timestamp}.{$rawBody}";
        $expected = base64_encode(hash_hmac('sha256', $signedContent, $keyBytes, binary: true));

        $split = preg_split('/\s+/', trim($signatureHeader));
        $candidates = is_array($split) ? $split : [];
        foreach ($candidates as $candidate) {
            if (! str_starts_with($candidate, 'v1,')) {
                continue;
            }
            $provided = substr($candidate, 3);
            if (hash_equals($expected, $provided)) {
                return true;
            }
        }

        return false;
    }

    private function decodeSecret(string $secret): string
    {
        if (! str_starts_with($secret, self::SECRET_PREFIX)) {
            throw new InvalidArgumentException('Webhook secret must start with whsec_.');
        }
        $bytes = base64_decode(substr($secret, strlen(self::SECRET_PREFIX)), strict: true);
        if ($bytes === false || strlen($bytes) !== 32) {
            throw new InvalidArgumentException('Webhook secret must decode to 32 bytes.');
        }

        return $bytes;
    }
}
