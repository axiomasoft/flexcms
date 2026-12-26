<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Trust\Data;

use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\TrustException;

final readonly class TrustKey
{
    /** @var non-empty-string */
    public string $rawPublicKey;

    public function __construct(
        public string $kid,
        public string $issuer,
        public string $format,
        public string $publicKeyB64,
        public string $role,
    ) {
        if ($kid === '' || $issuer === '' || $format === '' || $role === '') {
            throw new TrustException('invalid_trust_key', 'trust_roots', 'Trust key fields must be non-empty.', 400);
        }
        $decoded = CanonicalJson::decodeBase64Strict($publicKeyB64, 'publicKeyB64');
        if ($decoded === '' || strlen($decoded) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new TrustException(
                'invalid_public_key_length',
                'trust_roots',
                'Ed25519 public key must be exactly 32 bytes.',
                400,
                ['kid' => $kid],
            );
        }
        $this->rawPublicKey = $decoded;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $allowed = ['kid', 'issuer', 'format', 'publicKeyB64', 'role'];
        foreach (array_keys($data) as $key) {
            if (! in_array($key, $allowed, true)) {
                throw new TrustException('unknown_field', 'trust_roots', "Unknown trust key field: {$key}.", 400, ['field' => $key]);
            }
        }
        foreach (['kid', 'issuer', 'format', 'publicKeyB64'] as $req) {
            if (! isset($data[$req]) || ! is_string($data[$req]) || $data[$req] === '') {
                throw new TrustException('missing_field', 'trust_roots', "Missing trust key field: {$req}.", 400, ['field' => $req]);
            }
        }

        $format = $data['format'];
        $issuer = $data['issuer'];
        $role = isset($data['role']) && is_string($data['role']) && $data['role'] !== ''
            ? $data['role']
            : self::inferRole($format, $issuer);

        return new self(
            kid: $data['kid'],
            issuer: $issuer,
            format: $format,
            publicKeyB64: $data['publicKeyB64'],
            role: $role,
        );
    }

    public static function inferRole(string $format, string $issuer): string
    {
        return match ($format) {
            'entitlement.v1' => 'entitlement',
            'delivery.v1' => 'delivery',
            'block-data.v1' => 'block_data',
            'trust-root.v1' => 'trust_root',
            'release.v1' => str_starts_with($issuer, 'studio-') ? 'studio_release' : 'release',
            default => throw new TrustException('unsupported_format', 'trust_roots', "Unsupported key format: {$format}.", 400, ['format' => $format]),
        };
    }

    /**
     * @return array{kid: string, issuer: string, format: string, publicKeyB64: string, role: string}
     */
    public function toArray(): array
    {
        return [
            'kid' => $this->kid,
            'issuer' => $this->issuer,
            'format' => $this->format,
            'publicKeyB64' => $this->publicKeyB64,
            'role' => $this->role,
        ];
    }
}
