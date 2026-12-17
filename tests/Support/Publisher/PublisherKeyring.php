<?php

declare(strict_types=1);

namespace Tests\Support\Publisher;

use FlexCMS\Delivery\Trust\CanonicalJson;
use FlexCMS\Delivery\Trust\Data\TrustKey;
use FlexCMS\Delivery\Trust\Data\TrustRoots;
use RuntimeException;

final class PublisherKeyring
{
    /** @var array<string, array{kid: string, issuer: string, format: string, role: string, publicKeyB64: string, secretKeyB64: string}> */
    private array $keys;

    /** @var array{kid: string, publicKeyB64: string, secretKeyB64: string} */
    private array $rootKey;

    /**
     * @param  array<string, array{kid: string, issuer: string, format: string, role: string, publicKeyB64: string, secretKeyB64: string}>  $keys
     * @param  array{kid: string, publicKeyB64: string, secretKeyB64: string}  $rootKey
     */
    public function __construct(array $keys, array $rootKey, public readonly int $version = 1)
    {
        $this->keys = $keys;
        $this->rootKey = $rootKey;
    }

    /**
     * Reproducible deterministic test keyring shared between BuildSetup --fixture-trust
     * and BootstrapTrustTest e2e runs so delivered flex-setup.php bytes & SHA-256 match 1:1.
     */
    public static function deterministicTestFixture(int $version = 1, string $suffix = 'fixture'): self
    {
        $make = static function (string $slot, string $kid, string $issuer, string $format, string $role) use ($version, $suffix): array {
            $seed = hash('sha256', "flexcms-t05-fixture\0v{$version}\0{$suffix}\0{$slot}", true);
            $kp = sodium_crypto_sign_seed_keypair($seed);

            return [
                'kid' => $kid,
                'issuer' => $issuer,
                'format' => $format,
                'role' => $role,
                'publicKeyB64' => base64_encode(sodium_crypto_sign_publickey($kp)),
                'secretKeyB64' => base64_encode(sodium_crypto_sign_secretkey($kp)),
            ];
        };

        $rootSeed = hash('sha256', "flexcms-t05-fixture\0v{$version}\0{$suffix}\0root", true);
        $rootKp = sodium_crypto_sign_seed_keypair($rootSeed);
        $rootKey = [
            'kid' => "fixture-test-root-{$version}",
            'publicKeyB64' => base64_encode(sodium_crypto_sign_publickey($rootKp)),
            'secretKeyB64' => base64_encode(sodium_crypto_sign_secretkey($rootKp)),
        ];

        $keys = [
            'entitlement' => $make('entitlement', "fixture-ent-{$suffix}", 'issuer-test', 'entitlement.v1', 'entitlement'),
            'release' => $make('release', "fixture-rel-{$suffix}", 'issuer-test', 'release.v1', 'release'),
            'studio_release' => $make('studio_release', "fixture-studio-{$suffix}", 'studio-test', 'release.v1', 'studio_release'),
            'delivery' => $make('delivery', "fixture-dlv-{$suffix}", 'catalog-test', 'delivery.v1', 'delivery'),
            'block_data' => $make('block_data', "fixture-blk-{$suffix}", 'issuer-test', 'block-data.v1', 'block_data'),
        ];

        return new self($keys, $rootKey, $version);
    }

    public static function generate(int $version = 1, string $suffix = 'a'): self
    {
        $make = static function (string $kid, string $issuer, string $format, string $role): array {
            $kp = sodium_crypto_sign_keypair();

            return [
                'kid' => $kid,
                'issuer' => $issuer,
                'format' => $format,
                'role' => $role,
                'publicKeyB64' => base64_encode(sodium_crypto_sign_publickey($kp)),
                'secretKeyB64' => base64_encode(sodium_crypto_sign_secretkey($kp)),
            ];
        };

        $rootKp = sodium_crypto_sign_keypair();
        $rootKey = [
            'kid' => "test-root-{$version}",
            'publicKeyB64' => base64_encode(sodium_crypto_sign_publickey($rootKp)),
            'secretKeyB64' => base64_encode(sodium_crypto_sign_secretkey($rootKp)),
        ];

        $keys = [
            'entitlement' => $make("test-ent-{$suffix}", 'issuer-test', 'entitlement.v1', 'entitlement'),
            'release' => $make("test-rel-{$suffix}", 'issuer-test', 'release.v1', 'release'),
            'studio_release' => $make("test-studio-{$suffix}", 'studio-test', 'release.v1', 'studio_release'),
            'delivery' => $make("test-dlv-{$suffix}", 'catalog-test', 'delivery.v1', 'delivery'),
            'block_data' => $make("test-blk-{$suffix}", 'issuer-test', 'block-data.v1', 'block_data'),
        ];

        return new self($keys, $rootKey, $version);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'version' => $this->version,
            'rootKey' => $this->rootKey,
            'keys' => $this->keys,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            keys: (array) $data['keys'],
            rootKey: (array) $data['rootKey'],
            version: (int) ($data['version'] ?? 1),
        );
    }

    public function saveToFile(string $path): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        file_put_contents($path, CanonicalJson::encode($this->toArray()));
        @chmod($path, 0600);
    }

    public static function loadFromFile(string $path): self
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException("Unable to read keyring file: {$path}");
        }

        return self::fromArray((array) CanonicalJson::decodeStrict($raw));
    }

    /**
     * @return array{kid: string, issuer: string, format: string, role: string, publicKeyB64: string, secretKeyB64: string}
     */
    public function keyForRole(string $role): array
    {
        if (! isset($this->keys[$role])) {
            throw new RuntimeException("Unknown publisher keyring role: {$role}");
        }

        return $this->keys[$role];
    }

    /**
     * @return array{kid: string, publicKeyB64: string, secretKeyB64: string}
     */
    public function rootKey(): array
    {
        return $this->rootKey;
    }

    public function trustSetJson(): string
    {
        $publicKeys = [];
        foreach ($this->keys as $entry) {
            $publicKeys[] = [
                'kid' => $entry['kid'],
                'issuer' => $entry['issuer'],
                'format' => $entry['format'],
                'publicKeyB64' => $entry['publicKeyB64'],
                'role' => $entry['role'],
            ];
        }

        return CanonicalJson::encode([
            'testOnly' => true,
            'algorithm' => 'Ed25519',
            'keys' => $publicKeys,
        ]);
    }

    /**
     * @param  list<string>  $allowedStudioIssuers
     */
    public function trustRoots(array $allowedStudioIssuers = ['studio-test']): TrustRoots
    {
        $raw = $this->trustSetJson();
        $trustKeys = [];
        foreach ($this->keys as $entry) {
            $trustKeys[] = new TrustKey(
                kid: $entry['kid'],
                issuer: $entry['issuer'],
                format: $entry['format'],
                publicKeyB64: $entry['publicKeyB64'],
                role: $entry['role'],
            );
        }

        return new TrustRoots(
            version: $this->version,
            rootKid: $this->rootKey['kid'],
            rootPublicKeyB64: $this->rootKey['publicKeyB64'],
            trustSetDigest: CanonicalJson::sha256($raw),
            keys: $trustKeys,
            testOnly: true,
            allowedStudioIssuers: $allowedStudioIssuers,
        );
    }

    /**
     * Signs payload using Ed25519 over exact bytes "flexcms/<format>\x00<rawPayloadBytes>".
     *
     * @param  array<string, mixed>  $payloadData
     */
    public function signEnvelope(string $role, array $payloadData, ?string $rawPayloadOverride = null): string
    {
        $key = $this->keyForRole($role);
        $format = $key['format'];
        $payloadBytes = $rawPayloadOverride ?? CanonicalJson::encode($payloadData);
        $secretKey = base64_decode($key['secretKeyB64'], true);
        if ($secretKey === false) {
            throw new RuntimeException('Invalid secret key encoding.');
        }

        $message = 'flexcms/'.$format."\x00".$payloadBytes;
        $sig = sodium_crypto_sign_detached($message, $secretKey);

        return CanonicalJson::encode([
            'format' => $format,
            'kid' => $key['kid'],
            'payloadB64' => base64_encode($payloadBytes),
            'signatureB64' => base64_encode($sig),
        ]);
    }

    public function signRootRotation(self $nextKeyring, string $validFrom, string $validUntil): array
    {
        $nextTrustSet = $nextKeyring->trustSetJson();
        $candidate = [
            'format' => 'trust-root.v1',
            'version' => $nextKeyring->version,
            'previous' => $this->version,
            'kid' => $nextKeyring->rootKey['kid'],
            'publicKeyB64' => $nextKeyring->rootKey['publicKeyB64'],
            'trustSetDigest' => CanonicalJson::sha256($nextTrustSet),
            'validFrom' => $validFrom,
            'validUntil' => $validUntil,
        ];
        $payloadBytes = CanonicalJson::encode($candidate);
        $message = "flexcms/trust-root.v1\x00".$payloadBytes;

        $sigPrev = sodium_crypto_sign_detached($message, (string) base64_decode($this->rootKey['secretKeyB64'], true));
        $sigNext = sodium_crypto_sign_detached($message, (string) base64_decode($nextKeyring->rootKey['secretKeyB64'], true));

        return [
            'payloadB64' => base64_encode($payloadBytes),
            'signatures' => [
                ['kid' => $this->rootKey['kid'], 'signatureB64' => base64_encode($sigPrev)],
                ['kid' => $nextKeyring->rootKey['kid'], 'signatureB64' => base64_encode($sigNext)],
            ],
            'trustSetRawBytes' => $nextTrustSet,
            'candidate' => $candidate,
        ];
    }
}
