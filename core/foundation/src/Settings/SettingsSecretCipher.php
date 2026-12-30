<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Settings;

use InvalidArgumentException;
use RuntimeException;

/**
 * XChaCha20-Poly1305 AEAD envelope cipher for `sys_settings` secrets (ADR-006).
 *
 * Envelope format: `{"$enc":"xchacha20poly1305","kid":"...","n":"<b64>","c":"<b64>"}`.
 * AAD binds ciphertext to `tenant|scope_type|scope_ref|namespace|setting_key`.
 */
final readonly class SettingsSecretCipher
{
    public const string ENVELOPE_ALG = 'xchacha20poly1305';

    /** @var array<string, string> */
    private array $keys;

    /**
     * @param  array<string, string>  $keys  Map of kid => raw 32-byte key (or base64:.../hex:... encoded)
     */
    public function __construct(
        private string $activeKid,
        array $keys,
    ) {
        if ($this->activeKid === '') {
            throw new InvalidArgumentException('SettingsSecretCipher activeKid must be non-empty.');
        }

        $decoded = [];
        foreach ($keys as $kid => $rawKey) {
            if ($kid === '' || $rawKey === '') {
                continue;
            }
            $decoded[$kid] = self::normalizeKey($rawKey, $kid);
        }

        if (! isset($decoded[$this->activeKid])) {
            throw new InvalidArgumentException(sprintf(
                'SettingsSecretCipher activeKid "%s" is missing from keyring.',
                $this->activeKid,
            ));
        }

        $this->keys = $decoded;
    }

    public function activeKid(): string
    {
        return $this->activeKid;
    }

    /**
     * @return array{'$enc': string, kid: string, n: string, c: string}
     */
    public function encrypt(mixed $value, string $aad, ?string $kid = null): array
    {
        $targetKid = $kid ?? $this->activeKid;
        $key = $this->keys[$targetKid] ?? throw new InvalidArgumentException("Unknown encryption key id [{$targetKid}].");

        $plaintext = json_encode($value, JSON_THROW_ON_ERROR);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $aad, $nonce, $key);

        return [
            '$enc' => self::ENVELOPE_ALG,
            'kid' => $targetKid,
            'n' => base64_encode($nonce),
            'c' => base64_encode($ciphertext),
        ];
    }

    public function decrypt(mixed $envelope, string $aad): mixed
    {
        if (! self::isEnvelope($envelope)) {
            throw new RuntimeException('Encrypted setting payload is not a valid XChaCha20-Poly1305 envelope.');
        }

        $kid = $envelope['kid'];
        $key = $this->keys[$kid] ?? throw new RuntimeException("Unknown decryption key id [{$kid}].");

        $nonce = base64_decode($envelope['n'], true);
        $ciphertext = base64_decode($envelope['c'], true);
        if ($nonce === false
            || $ciphertext === false
            || strlen($nonce) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES) {
            throw new RuntimeException('Corrupted XChaCha20-Poly1305 envelope encoding.');
        }

        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ciphertext, $aad, $nonce, $key);
        if ($plaintext === false) {
            throw new RuntimeException('Failed to authenticate encrypted setting payload (AAD or key mismatch).');
        }

        return json_decode($plaintext, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array{'$enc': string, kid: string, n: string, c: string}
     */
    public function reencrypt(mixed $envelope, string $aad, ?string $toKid = null): array
    {
        $plaintext = $this->decrypt($envelope, $aad);

        return $this->encrypt($plaintext, $aad, $toKid ?? $this->activeKid);
    }

    /**
     * @phpstan-assert-if-true array{'$enc': string, kid: string, n: string, c: string} $value
     */
    public static function isEnvelope(mixed $value): bool
    {
        return is_array($value)
            && ($value['$enc'] ?? null) === self::ENVELOPE_ALG
            && is_string($value['kid'] ?? null) && $value['kid'] !== ''
            && is_string($value['n'] ?? null) && $value['n'] !== ''
            && is_string($value['c'] ?? null) && $value['c'] !== '';
    }

    public static function buildAad(
        ?string $tenantId,
        string $scopeType,
        ?string $scopeId,
        ?string $scopeKey,
        string $namespace,
        string $settingKey,
    ): string {
        $scopeRef = $scopeId ?? ($scopeKey ?? '');

        return implode('|', [
            $tenantId ?? '',
            $scopeType,
            $scopeRef,
            $namespace,
            $settingKey,
        ]);
    }

    private static function normalizeKey(string $raw, string $kid): string
    {
        if (str_starts_with($raw, 'base64:')) {
            $decoded = base64_decode(substr($raw, 7), true);
            if ($decoded === false || strlen($decoded) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
                throw new InvalidArgumentException("Invalid base64 key length for kid [{$kid}].");
            }

            return $decoded;
        }

        if (str_starts_with($raw, 'hex:')) {
            $decoded = hex2bin(substr($raw, 4));
            if ($decoded === false || strlen($decoded) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
                throw new InvalidArgumentException("Invalid hex key length for kid [{$kid}].");
            }

            return $decoded;
        }

        if (strlen($raw) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            throw new InvalidArgumentException(sprintf(
                'SettingsSecretCipher key for kid [%s] must be exactly %d bytes.',
                $kid,
                SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES,
            ));
        }

        return $raw;
    }
}
