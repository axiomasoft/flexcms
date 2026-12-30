<?php

declare(strict_types=1);

namespace FlexCMS\Webhooks\Internal;

use FlexCMS\Webhooks\Contracts\WebhookSigner;
use FlexCMS\Webhooks\Data\WebhookSignedHeaders;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Packman\Config\Data\SecretRef;

#[Internal]
final readonly class HmacWebhookSigner implements WebhookSigner
{
    private const string SECRET_PREFIX = 'whsec_';

    private const int SECRET_BYTES = 32;

    public function __construct(
        private WebhookKeyRing $keyRing,
    ) {}

    public function sign(
        string $deliveryId,
        int $timestamp,
        string $rawBody,
        array $secretRefs,
    ): WebhookSignedHeaders {
        $content = "{$deliveryId}.{$timestamp}.{$rawBody}";
        $keys = $this->keyRing->resolveForSigning(
            secretRefs: $secretRefs,
            timestamp: $timestamp,
        );
        $signatures = [];

        foreach ($keys as $secret) {
            $bytes = $this->decodeSecret($secret);
            $digest = hash_hmac(
                algo: 'sha256',
                data: $content,
                key: $bytes,
                binary: true,
            );
            $signatures[] = 'v1,'.base64_encode($digest);
        }

        return new WebhookSignedHeaders(
            id: $deliveryId,
            timestamp: $timestamp,
            signatures: $signatures,
        );
    }

    private function decodeSecret(SecretRef $secret): string
    {
        $wire = $secret->reveal();

        if (! str_starts_with($wire, self::SECRET_PREFIX)) {
            throw new InvalidArgumentException('Webhook secret has an invalid format.');
        }

        $encoded = substr($wire, strlen(self::SECRET_PREFIX));
        $bytes = base64_decode(string: $encoded, strict: true);

        if ($bytes === false
            || strlen($bytes) !== self::SECRET_BYTES
            || ! hash_equals(base64_encode($bytes), $encoded)) {
            throw new InvalidArgumentException('Webhook secret has an invalid format.');
        }

        return $bytes;
    }
}
