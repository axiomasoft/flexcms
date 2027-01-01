<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal\Cache;

use AzGuard\Configuration\Internal\CacheSigningConfig;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Config\Repository;
use Packman\Attributes\Internal;

/** @internal Authenticates bounded, versioned raw contribution payloads before object instantiation. */
#[Internal]
final class SignedEnvelope
{
    public const int MAX_BYTES = 1048576;

    public const int MAX_TTL = 3600;

    /** @var array{tuple: array{mixed, mixed, mixed, mixed}, instance: ?self}|null */
    private static ?array $cached = null;

    /** @var array<string, array{derived: string, until: ?DateTimeImmutable}> */
    private readonly array $derivedKeys;

    /** @param array<string, array{key: string, until: ?DateTimeImmutable}> $keys */
    private function __construct(
        private readonly string $namespace,
        private readonly string $active,
        array $keys,
    ) {
        $derived = [];

        foreach ($keys as $id => $entry) {
            $derived[$id] = [
                'derived' => hash_hkdf('sha256', $entry['key'], 32, 'azguard.permission-sets.v1', $namespace),
                'until' => $entry['until'],
            ];
        }

        $this->derivedKeys = $derived;
    }

    public static function fromConfig(Repository $config): ?self
    {
        $tuple = CacheSigningConfig::rawTuple($config);

        if (self::$cached !== null && self::$cached['tuple'] === $tuple) {
            return self::$cached['instance'];
        }

        $signing = CacheSigningConfig::fromParts($tuple[0], $tuple[1], $tuple[2], $tuple[3]);
        $instance = $signing === null ? null : new self($signing['namespace'], $signing['active'], $signing['keys']);
        self::$cached = ['tuple' => $tuple, 'instance' => $instance];

        return $instance;
    }

    public function encode(string $key, string $payload, DateTimeImmutable $now, DateTimeImmutable $until): ?string
    {
        if (strlen($payload) > self::MAX_BYTES || $until <= $now || $until > $now->modify('+'.self::MAX_TTL.' seconds')) {
            return null;
        }
        $data = ['v' => 1, 'kid' => $this->active, 'namespace' => $this->namespace, 'keyDigest' => hash('sha256', $key),
            'issuedAtUTC' => self::time($now), 'validUntilUTC' => self::time($until), 'payloadBase64' => base64_encode($payload)];
        $data['macHex'] = $this->mac(['1', $data['kid'], $data['namespace'], $data['keyDigest'], $data['issuedAtUTC'], $data['validUntilUTC'], $payload], $this->derivedKeys[$this->active]['derived']);
        $json = json_encode($data, JSON_UNESCAPED_SLASHES);

        return is_string($json) && strlen($json) <= self::MAX_BYTES ? $json : null;
    }

    /** @return array{payload: string, validUntil: DateTimeImmutable}|null */
    public function decode(mixed $stored, string $key, DateTimeImmutable $now): ?array
    {
        $inspection = $this->inspect($stored, $key, $now);

        return $inspection['status'] === 'valid'
            ? ['payload' => $inspection['payload'], 'validUntil' => $inspection['validUntil']]
            : null;
    }

    /** @return array{status: 'valid', payload: string, validUntil: DateTimeImmutable}|array{status: 'future'|'invalid'} */
    public function inspect(mixed $stored, string $key, DateTimeImmutable $now): array
    {
        if (! is_string($stored) || strlen($stored) > self::MAX_BYTES) {
            return ['status' => 'invalid'];
        }
        $data = json_decode($stored, true, 4);

        if (! is_array($data) || count($data) !== 8 || ($data['v'] ?? null) !== 1
            || json_encode($data, JSON_UNESCAPED_SLASHES) !== $stored) {
            return ['status' => 'invalid'];
        }

        if (! is_string($data['kid'] ?? null) || ! is_string($data['namespace'] ?? null)
            || ! is_string($data['keyDigest'] ?? null) || ! is_string($data['issuedAtUTC'] ?? null)
            || ! is_string($data['validUntilUTC'] ?? null) || ! is_string($data['payloadBase64'] ?? null)
            || ! is_string($data['macHex'] ?? null)) {
            return ['status' => 'invalid'];
        }
        $kid = $data['kid'];
        $issued = CacheSigningConfig::parseTime($data['issuedAtUTC']);
        $until = CacheSigningConfig::parseTime($data['validUntilUTC']);

        if (! isset($this->derivedKeys[$kid]) || $data['namespace'] !== $this->namespace
            || ! hash_equals(hash('sha256', $key), $data['keyDigest']) || $issued === null || $until === null
            || $until <= $now || $until <= $issued || $until > $issued->modify('+'.self::MAX_TTL.' seconds')
            || ($this->derivedKeys[$kid]['until'] !== null && $now >= $this->derivedKeys[$kid]['until'])
            || preg_match('/\A[0-9a-f]{64}\z/', $data['macHex']) !== 1) {
            return ['status' => 'invalid'];
        }
        $payload = base64_decode($data['payloadBase64'], true);

        if (! is_string($payload) || strlen($payload) > self::MAX_BYTES || base64_encode($payload) !== $data['payloadBase64']
            || ! hash_equals($this->mac(['1', $kid, $data['namespace'], $data['keyDigest'], $data['issuedAtUTC'], $data['validUntilUTC'], $payload], $this->derivedKeys[$kid]['derived']), $data['macHex'])) {
            return ['status' => 'invalid'];
        }

        if ($issued > $now) {
            return ['status' => 'future'];
        }

        return ['status' => 'valid', 'payload' => $payload, 'validUntil' => $until];
    }

    /** @param list<string> $parts */
    private function mac(array $parts, string $derivedKey): string
    {
        $framed = '';
        foreach ($parts as $part) {
            $framed .= pack('N', strlen($part)).$part;
        }

        return hash_hmac('sha256', $framed, $derivedKey);
    }

    private static function time(DateTimeImmutable $time): string
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
