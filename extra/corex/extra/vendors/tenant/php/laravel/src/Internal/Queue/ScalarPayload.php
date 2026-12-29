<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Queue;

use InvalidArgumentException;
use JsonException;
use Packman\Attributes\Internal;
use Tenant\Data\Context\Purpose;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Queue\QueueRegistry;

/** @internal Validated transport data, never an authority verdict. */
#[Internal]
final readonly class ScalarPayload
{
    /** @var array<string, int> */
    private const array FIELD_MAX_BYTES = [
        'wire' => 65536,
        'purpose' => 128,
        'producer' => 256,
        'handler' => 256,
        'signature' => 128,
    ];

    /** @param array<string, bool|int|string|null> $data */
    private function __construct(public string $wire, public Purpose $purpose, public string $producer, public string $handler, public array $data) {}

    public static function parse(mixed $raw, QueueRegistry $registry): self
    {
        if (! is_array($raw) || array_keys($raw) !== ['wire', 'purpose', 'producer', 'handler', 'data', 'signature']) {
            throw new TenantFailure('denied');
        }
        foreach (self::FIELD_MAX_BYTES as $key => $maxBytes) {
            if (! is_string($raw[$key])
                || $raw[$key] === ''
                || strlen($raw[$key]) > $maxBytes
                || preg_match('//u', $raw[$key]) !== 1) {
                throw new TenantFailure('denied');
            }
        }
        $data = self::data($raw['data']);
        try {
            $bytes = FrozenIntent::bytes([
                'wire' => $raw['wire'],
                'purpose' => $raw['purpose'],
                'producer' => $raw['producer'],
                'handler' => $raw['handler'],
                'data' => $data,
            ]);
        } catch (JsonException) {
            throw new TenantFailure('denied');
        }
        if (! $registry->verifySignature($bytes, $raw['signature'])) {
            throw new TenantFailure('denied');
        }

        try {
            $purpose = new Purpose($raw['purpose']);
        } catch (InvalidArgumentException) {
            throw new TenantFailure('denied');
        }

        // Assign validated fields explicitly so no untrusted value is cast/coerced.
        return new self($raw['wire'], $purpose, $raw['producer'], $raw['handler'], $data);
    }

    /** @return array<string, bool|int|string|null> */
    public static function data(mixed $raw): array
    {
        if (! is_array($raw) || count($raw) > 64) {
            throw new TenantFailure('denied');
        }
        $data = [];
        foreach ($raw as $key => $value) {
            if (! is_string($key)
                || strlen($key) > 256
                || preg_match('//u', $key) !== 1
                || (! is_string($value) && ! is_int($value) && ! is_bool($value) && $value !== null)
                || (is_string($value) && (strlen($value) > 16384 || preg_match('//u', $value) !== 1))) {
                throw new TenantFailure('denied');
            }
            $data[$key] = $value;
        }

        return $data;
    }
}
