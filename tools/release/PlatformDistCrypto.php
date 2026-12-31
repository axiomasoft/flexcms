<?php

declare(strict_types=1);

namespace FlexCMS\Release;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use RuntimeException;

/**
 * Shared Ed25519 signing, RFC 8785 JCS canonicalization, keyring policy enforcement,
 * SemVer monotonicity checks, and atomic filesystem publishing helpers for `platform-dist`.
 */
final class PlatformDistCrypto
{
    public const string SIGNATURE_DOMAIN_PREFIX = "flexcms.platform-dist.v1\0";

    public const string SIGNATURE_DOMAIN_PREFIX_DISPLAY = 'flexcms.platform-dist.v1\0';

    public const string MANIFEST_FORMAT = 'flexcms.platform-dist-manifest.v1';

    public const string SIGNATURE_FORMAT = 'flexcms.platform-dist-signature.v1';

    public const string KEYRING_FORMAT = 'flexcms.platform-trust-keyring.v1';

    public const string CANONICALIZATION = 'rfc8785-jcs';

    public const string ALGORITHM = 'ed25519';

    private const string PKCS8_ED25519_PREFIX = "\x30\x2e\x02\x01\x00\x30\x05\x06\x03\x2b\x65\x70\x04\x22\x04\x20";

    private const string SPKI_ED25519_PREFIX = "\x30\x2a\x30\x05\x06\x03\x2b\x65\x70\x03\x21\x00";

    /**
     * @return array{secretKey: string, publicKey: string}
     */
    public static function parseEd25519PrivateKey(string $pathOrContent): array
    {
        $raw = is_file($pathOrContent) ? file_get_contents($pathOrContent) : $pathOrContent;
        if (! is_string($raw) || trim($raw) === '') {
            throw new RuntimeException('Signing key is empty or unreadable.');
        }

        $trimmed = trim($raw);
        if (str_contains($trimmed, '-----BEGIN PRIVATE KEY-----')) {
            $body = self::extractPemBody($trimmed, 'PRIVATE KEY');
            $der = base64_decode($body, true);
            if ($der === false || strlen($der) !== 48 || ! str_starts_with($der, self::PKCS8_ED25519_PREFIX)) {
                throw new RuntimeException('Unsupported PKCS#8 Ed25519 private key encoding.');
            }
            $seed = substr($der, 16, 32);
            if ($seed === '') {
                throw new RuntimeException('Invalid Ed25519 seed.');
            }
            $keypair = sodium_crypto_sign_seed_keypair($seed);

            return [
                'secretKey' => sodium_crypto_sign_secretkey($keypair),
                'publicKey' => sodium_crypto_sign_publickey($keypair),
            ];
        }

        $decoded = base64_decode($trimmed, true);
        if ($decoded === false) {
            throw new RuntimeException('Signing key must be a PKCS#8 PEM or base64-encoded Ed25519 key.');
        }

        if (strlen($decoded) === SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            $keypair = sodium_crypto_sign_seed_keypair($decoded);

            return [
                'secretKey' => sodium_crypto_sign_secretkey($keypair),
                'publicKey' => sodium_crypto_sign_publickey($keypair),
            ];
        }

        if (strlen($decoded) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            return [
                'secretKey' => $decoded,
                'publicKey' => sodium_crypto_sign_publickey_from_secretkey($decoded),
            ];
        }

        throw new RuntimeException('Invalid Ed25519 private key length.');
    }

    public static function parseEd25519PublicKey(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            throw new RuntimeException('Public key must be non-empty.');
        }

        if (str_contains($trimmed, '-----BEGIN PUBLIC KEY-----')) {
            $body = self::extractPemBody($trimmed, 'PUBLIC KEY');
            $der = base64_decode($body, true);
            if ($der === false || strlen($der) !== 44 || ! str_starts_with($der, self::SPKI_ED25519_PREFIX)) {
                throw new RuntimeException('Unsupported SPKI Ed25519 public key encoding.');
            }

            return substr($der, 12, 32);
        }

        $decoded = base64_decode($trimmed, true);
        if ($decoded === false || base64_encode($decoded) !== $trimmed) {
            throw new RuntimeException('Public key must be canonical base64 or SPKI PEM.');
        }

        if (strlen($decoded) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return $decoded;
        }

        if (strlen($decoded) === 44 && str_starts_with($decoded, self::SPKI_ED25519_PREFIX)) {
            return substr($decoded, 12, 32);
        }

        throw new RuntimeException('Invalid Ed25519 public key length.');
    }

    /**
     * @return array{
     *     format: string,
     *     keys: array<string, array{
     *         key_id: string,
     *         profile: string,
     *         algorithm: string,
     *         pubkey: string,
     *         raw_pubkey: string,
     *         not_before: DateTimeImmutable,
     *         not_after: DateTimeImmutable,
     *         revoked: bool
     *     }>
     * }
     */
    public static function loadKeyring(string $keyringPath): array
    {
        if (! is_file($keyringPath)) {
            throw new RuntimeException("Trust keyring not found: {$keyringPath}");
        }
        $raw = file_get_contents($keyringPath);
        if ($raw === false) {
            throw new RuntimeException("Unable to read trust keyring: {$keyringPath}");
        }
        $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new RuntimeException('Trust keyring must be a JSON object.');
        }
        if (($decoded['format'] ?? null) !== self::KEYRING_FORMAT) {
            throw new RuntimeException('Unsupported trust keyring format.');
        }
        $rawKeys = $decoded['keys'] ?? null;
        if (! is_array($rawKeys) || $rawKeys === []) {
            throw new RuntimeException('Trust keyring contains no keys.');
        }

        $keys = [];
        foreach ($rawKeys as $entry) {
            if (! is_array($entry)) {
                throw new RuntimeException('Invalid key entry in trust keyring.');
            }
            $keyId = self::requireString($entry['key_id'] ?? null, 'keys[].key_id');
            if (isset($keys[$keyId])) {
                throw new RuntimeException("Duplicate key_id in trust keyring: {$keyId}");
            }
            $profile = self::requireString($entry['profile'] ?? null, "keys[{$keyId}].profile");
            if (! in_array($profile, ['prod', 'pipeline', 'dev'], true)) {
                throw new RuntimeException("Invalid profile '{$profile}' for key '{$keyId}'.");
            }
            $algorithm = self::requireString($entry['algorithm'] ?? null, "keys[{$keyId}].algorithm");
            if ($algorithm !== self::ALGORITHM) {
                throw new RuntimeException("Unsupported algorithm '{$algorithm}' for key '{$keyId}'.");
            }
            $pubkey = self::requireString($entry['pubkey'] ?? null, "keys[{$keyId}].pubkey");
            $rawPub = self::parseEd25519PublicKey($pubkey);
            $notBefore = self::parseUtcTimestamp(
                self::requireString($entry['not_before'] ?? null, "keys[{$keyId}].not_before"),
                "keys[{$keyId}].not_before",
            );
            $notAfter = self::parseUtcTimestamp(
                self::requireString($entry['not_after'] ?? null, "keys[{$keyId}].not_after"),
                "keys[{$keyId}].not_after",
            );
            $revoked = $entry['revoked'] ?? null;
            if (! is_bool($revoked)) {
                throw new RuntimeException("Field keys[{$keyId}].revoked must be boolean.");
            }
            if ($notAfter < $notBefore) {
                throw new RuntimeException("Invalid validity window for key '{$keyId}'.");
            }

            $keys[$keyId] = [
                'key_id' => $keyId,
                'profile' => $profile,
                'algorithm' => $algorithm,
                'pubkey' => base64_encode($rawPub),
                'raw_pubkey' => $rawPub,
                'not_before' => $notBefore,
                'not_after' => $notAfter,
                'revoked' => $revoked,
            ];
        }

        return [
            'format' => self::KEYRING_FORMAT,
            'keys' => $keys,
        ];
    }

    /**
     * @param  array{
     *     key_id: string,
     *     profile: string,
     *     algorithm: string,
     *     pubkey: string,
     *     raw_pubkey: string,
     *     not_before: DateTimeImmutable,
     *     not_after: DateTimeImmutable,
     *     revoked: bool
     * }  $key
     */
    public static function assertKeyAllowedForProfile(array $key, string $profile, DateTimeImmutable $now): void
    {
        if (! in_array($profile, ['prod', 'pipeline', 'dev'], true)) {
            throw new RuntimeException("Unsupported verification profile: {$profile}");
        }

        $keyId = $key['key_id'];
        if ($key['revoked']) {
            throw new RuntimeException("Signing key '{$keyId}' is revoked.");
        }
        if ($now < $key['not_before']) {
            throw new RuntimeException("Signing key '{$keyId}' is not yet valid.");
        }
        if ($now > $key['not_after']) {
            throw new RuntimeException("Signing key '{$keyId}' has expired.");
        }

        if ($profile === 'prod') {
            if (! str_starts_with($keyId, 'prod-') || $key['profile'] !== 'prod') {
                throw new RuntimeException("Key '{$keyId}' (profile={$key['profile']}) is forbidden under --profile=prod.");
            }

            return;
        }

        if ($profile === 'pipeline') {
            $allowedPrefix = str_starts_with($keyId, 'prod-') || str_starts_with($keyId, 'pipeline-');
            if (! $allowedPrefix || ! in_array($key['profile'], ['prod', 'pipeline'], true)) {
                throw new RuntimeException("Key '{$keyId}' (profile={$key['profile']}) is forbidden under --profile=pipeline.");
            }

            return;
        }

        $devAllowedPrefix = str_starts_with($keyId, 'prod-') || str_starts_with($keyId, 'pipeline-') || str_starts_with($keyId, 'dev-');
        if (! $devAllowedPrefix) {
            throw new RuntimeException("Key '{$keyId}' has invalid key_id prefix for profile '{$profile}'.");
        }
    }

    /**
     * @param  array{
     *     format: string,
     *     keys: array<string, array{
     *         key_id: string,
     *         profile: string,
     *         algorithm: string,
     *         pubkey: string,
     *         raw_pubkey: string,
     *         not_before: DateTimeImmutable,
     *         not_after: DateTimeImmutable,
     *         revoked: bool
     *     }>
     * }  $keyring
     */
    public static function resolveKeyIdForPublicKey(array $keyring, string $rawPublicKey, ?string $explicitKeyId = null): string
    {
        if ($explicitKeyId !== null && $explicitKeyId !== '') {
            if (! isset($keyring['keys'][$explicitKeyId])) {
                throw new RuntimeException("Requested key_id '{$explicitKeyId}' not found in trust keyring.");
            }
            if (! hash_equals($keyring['keys'][$explicitKeyId]['raw_pubkey'], $rawPublicKey)) {
                throw new RuntimeException("Private key does not match public key for key_id '{$explicitKeyId}'.");
            }

            return $explicitKeyId;
        }

        $matches = [];
        foreach ($keyring['keys'] as $keyId => $entry) {
            if (hash_equals($entry['raw_pubkey'], $rawPublicKey)) {
                $matches[] = $keyId;
            }
        }
        if ($matches === []) {
            throw new RuntimeException('Signing public key is not registered in trust keyring.');
        }
        if (count($matches) > 1) {
            throw new RuntimeException('Signing public key matches multiple keyring entries; specify --key-id explicitly.');
        }

        return $matches[0];
    }

    public static function signingPayload(string $target, string $jcsSha256): string
    {
        return self::SIGNATURE_DOMAIN_PREFIX.$target."\0".$jcsSha256;
    }

    public static function jcsSha256(string $rawJson): string
    {
        $canonical = (new JcsCanonicalizer)->canonicalize($rawJson);

        return hash('sha256', $canonical);
    }

    /**
     * @return array{
     *     format: string,
     *     algorithm: string,
     *     canonicalization: string,
     *     domain_prefix: string,
     *     target: string,
     *     key_id: string,
     *     file_sha256: string,
     *     jcs_sha256: string,
     *     signature: string
     * }
     */
    public static function signJsonFile(string $target, string $rawBytes, string $keyId, string $secretKey): array
    {
        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new RuntimeException('Invalid Ed25519 secret key length.');
        }

        $jcsSha256 = self::jcsSha256($rawBytes);
        $message = self::signingPayload($target, $jcsSha256);
        $signature = sodium_crypto_sign_detached($message, $secretKey);

        return [
            'format' => self::SIGNATURE_FORMAT,
            'algorithm' => self::ALGORITHM,
            'canonicalization' => self::CANONICALIZATION,
            'domain_prefix' => self::SIGNATURE_DOMAIN_PREFIX_DISPLAY,
            'target' => $target,
            'key_id' => $keyId,
            'file_sha256' => hash('sha256', $rawBytes),
            'jcs_sha256' => $jcsSha256,
            'signature' => base64_encode($signature),
        ];
    }

    /**
     * @param  array<string, mixed>  $envelope
     * @param  array{
     *     format: string,
     *     keys: array<string, array{
     *         key_id: string,
     *         profile: string,
     *         algorithm: string,
     *         pubkey: string,
     *         raw_pubkey: string,
     *         not_before: DateTimeImmutable,
     *         not_after: DateTimeImmutable,
     *         revoked: bool
     *     }>
     * }  $keyring
     */
    public static function verifyJsonSignature(
        string $target,
        string $rawBytes,
        array $envelope,
        array $keyring,
        string $profile,
        DateTimeImmutable $now,
    ): string {
        if (($envelope['format'] ?? null) !== self::SIGNATURE_FORMAT) {
            throw new RuntimeException("Invalid signature envelope format for '{$target}'.");
        }
        if (($envelope['algorithm'] ?? null) !== self::ALGORITHM) {
            throw new RuntimeException("Unsupported signature algorithm for '{$target}'.");
        }
        if (($envelope['canonicalization'] ?? null) !== self::CANONICALIZATION) {
            throw new RuntimeException("Unsupported canonicalization in signature for '{$target}'.");
        }
        if (($envelope['domain_prefix'] ?? null) !== self::SIGNATURE_DOMAIN_PREFIX_DISPLAY) {
            throw new RuntimeException("Invalid signature domain_prefix for '{$target}'.");
        }
        if (($envelope['target'] ?? null) !== $target) {
            throw new RuntimeException("Signature target mismatch: expected '{$target}'.");
        }

        $keyId = self::requireString($envelope['key_id'] ?? null, "{$target}.sig.key_id");
        $key = $keyring['keys'][$keyId] ?? null;
        if ($key === null) {
            throw new RuntimeException("Unknown signing key_id '{$keyId}' for '{$target}'.");
        }
        self::assertKeyAllowedForProfile($key, $profile, $now);

        $declaredFileSha = self::requireString($envelope['file_sha256'] ?? null, "{$target}.sig.file_sha256");
        $actualFileSha = hash('sha256', $rawBytes);
        if (! hash_equals($declaredFileSha, $actualFileSha)) {
            throw new RuntimeException("File SHA-256 mismatch for '{$target}'.");
        }

        $declaredJcsSha = self::requireString($envelope['jcs_sha256'] ?? null, "{$target}.sig.jcs_sha256");
        $actualJcsSha = self::jcsSha256($rawBytes);
        if (! hash_equals($declaredJcsSha, $actualJcsSha)) {
            throw new RuntimeException("RFC 8785 JCS SHA-256 mismatch for '{$target}'.");
        }

        $sigB64 = self::requireString($envelope['signature'] ?? null, "{$target}.sig.signature");
        $sigBytes = base64_decode($sigB64, true);
        if ($sigBytes === false || base64_encode($sigBytes) !== $sigB64 || strlen($sigBytes) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new RuntimeException("Invalid Ed25519 signature bytes for '{$target}'.");
        }

        $message = self::signingPayload($target, $actualJcsSha);
        if ($key['raw_pubkey'] === '' || ! sodium_crypto_sign_verify_detached($sigBytes, $message, $key['raw_pubkey'])) {
            throw new RuntimeException("Ed25519 signature verification failed for '{$target}'.");
        }

        return $keyId;
    }

    public static function isValidSemver(string $version): bool
    {
        return preg_match('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?$/', $version) === 1;
    }

    public static function assertMonotonicVersion(string $version, string $floor, bool $strictBump = false): void
    {
        if (! self::isValidSemver($version)) {
            throw new RuntimeException("Invalid SemVer dist_version: '{$version}'.");
        }
        if (! self::isValidSemver($floor)) {
            throw new RuntimeException("Invalid SemVer floor version: '{$floor}'.");
        }

        $cmp = version_compare($version, $floor);
        if ($strictBump ? $cmp <= 0 : $cmp < 0) {
            $op = $strictBump ? '>' : '>=';
            throw new RuntimeException("dist_version '{$version}' must be monotonically {$op} '{$floor}'.");
        }
    }

    public static function parseUtcTimestamp(string $value, string $field): DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $value) !== 1) {
            throw new RuntimeException("Field {$field} must be RFC3339 UTC (YYYY-MM-DDTHH:MM:SSZ).");
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
        if ($dt === false || $dt->format('Y-m-d\TH:i:s\Z') !== $value) {
            throw new RuntimeException("Field {$field} is not a valid calendar UTC timestamp.");
        }

        return $dt;
    }

    public static function atomicWriteFile(string $targetPath, string $contents): void
    {
        $dir = dirname($targetPath);
        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException("Unable to create directory: {$dir}");
        }
        $tmpPath = $dir.'/.'.basename($targetPath).'.tmp-'.getmypid().'-'.bin2hex(random_bytes(4));
        if (file_put_contents($tmpPath, $contents) !== strlen($contents)) {
            if (is_file($tmpPath)) {
                unlink($tmpPath);
            }
            throw new RuntimeException("Failed writing temp file: {$tmpPath}");
        }
        chmod($tmpPath, 0644);
        if (! rename($tmpPath, $targetPath)) {
            unlink($tmpPath);
            throw new RuntimeException("Failed atomic rename into: {$targetPath}");
        }
    }

    public static function atomicReplaceDir(string $stagingDir, string $targetDir): void
    {
        $parentDir = dirname($targetDir);
        if (! is_dir($parentDir) && ! mkdir($parentDir, 0755, true) && ! is_dir($parentDir)) {
            throw new RuntimeException("Unable to create parent directory: {$parentDir}");
        }

        $backupDir = null;
        if (is_dir($targetDir)) {
            $backupDir = $parentDir.'/.'.basename($targetDir).'.bak-'.getmypid().'-'.bin2hex(random_bytes(4));
            if (! rename($targetDir, $backupDir)) {
                throw new RuntimeException("Failed moving existing directory aside: {$targetDir}");
            }
        }

        if (! rename($stagingDir, $targetDir)) {
            if ($backupDir !== null && is_dir($backupDir)) {
                rename($backupDir, $targetDir);
            }
            throw new RuntimeException("Failed atomic directory publish to: {$targetDir}");
        }

        if ($backupDir !== null && is_dir($backupDir)) {
            self::removeDir($backupDir);
        }
    }

    public static function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if (! $item instanceof \SplFileInfo) {
                continue;
            }
            if ($item->isDir() && ! $item->isLink()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public static function sortKeysRecursive(array $data): array
    {
        if (array_is_list($data)) {
            $out = [];
            foreach ($data as $item) {
                $out[] = is_array($item) ? self::sortKeysRecursive($item) : $item;
            }

            return $out;
        }

        ksort($data, SORT_STRING);
        $out = [];
        foreach ($data as $k => $v) {
            $out[$k] = is_array($v) ? self::sortKeysRecursive($v) : $v;
        }

        return $out;
    }

    private static function extractPemBody(string $pem, string $label): string
    {
        $pattern = sprintf('/-----BEGIN %s-----(.*?)-----END %s-----/s', preg_quote($label, '/'), preg_quote($label, '/'));
        if (preg_match($pattern, $pem, $matches) !== 1) {
            throw new RuntimeException("Malformed {$label} PEM block.");
        }

        return (string) preg_replace('/\s+/', '', $matches[1]);
    }

    private static function requireString(mixed $value, string $label): string
    {
        if (! is_string($value) || $value === '') {
            throw new RuntimeException("Expected non-empty string for {$label}.");
        }

        return $value;
    }
}
