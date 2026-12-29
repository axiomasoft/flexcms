<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Services;

use InvalidArgumentException;
use Packman\Attributes\Internal;

/**
 * Versioned SHA-256 of a canonical JSON intent (version 1).
 *
 * Object keys are sorted lexicographically at every object. Arrays keep the
 * caller's order. A missing field stays missing; JSON null stays present.
 * Strings are not trimmed and are not Unicode-normalized.
 */
#[Internal]
final readonly class OperationFingerprint
{
    private const int MAX_DEPTH = 64;

    private function __construct(
        public int $version,
        public string $digest,
    ) {}

    /**
     * @param  array<mixed>  $intent
     */
    public static function version1(array $intent): self
    {
        $json = json_encode(
            self::canonicalize($intent),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        return new self(1, hash('sha256', $json));
    }

    public static function fromDigest(int $version, string $digest): self
    {
        if ($version < 1) {
            throw new InvalidArgumentException('Fingerprint version must be at least 1.');
        }

        if (preg_match('/^[0-9a-f]{64}$/', $digest) !== 1) {
            throw new InvalidArgumentException('Fingerprint digest must be 64 lowercase hex characters.');
        }

        return new self($version, $digest);
    }

    public function matches(self $other): bool
    {
        return $this->version === $other->version && hash_equals($this->digest, $other->digest);
    }

    private static function canonicalize(mixed $value, int $depth = 1): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidArgumentException('Fingerprint payload exceeds maximum nesting depth.');
        }

        if ($value === null || is_bool($value) || is_int($value) || is_string($value)) {
            return $value;
        }

        if (is_float($value)) {
            if (! is_finite($value)) {
                throw new InvalidArgumentException('Fingerprint rejects non-finite numbers.');
            }

            return $value;
        }

        if (! is_array($value)) {
            throw new InvalidArgumentException('Fingerprint values must be JSON scalars or arrays.');
        }

        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::canonicalize($item, $depth + 1), $value);
        }

        $keys = array_map(strval(...), array_keys($value));
        sort($keys, SORT_STRING);
        $canonical = [];

        foreach ($keys as $key) {
            $canonical[$key] = self::canonicalize($value[$key], $depth + 1);
        }

        return $canonical;
    }
}
