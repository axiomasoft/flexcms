<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Support\Internal\CanonicalJson;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/** Canonical immutable JSON; object order is independent of each database's JSON storage. */
#[Internal]
final class DeliveryJson
{
    /** @param array<string, mixed> $value */
    public static function encode(array $value): string
    {
        return self::encodeCanonical(self::canonical($value));
    }

    /**
     * Validate, reject credentials, and canonicalize a JSON object without serializing yet.
     *
     * @param  array<string, mixed>  $value
     * @return array<array-key, mixed>
     */
    public static function canonical(array $value): array
    {
        $copy = ImmutableJson::object($value);
        self::rejectCredentials($copy);

        return CanonicalJson::of($copy);
    }

    /** @param array<array-key, mixed> $canonical */
    public static function encodeCanonical(array $canonical): string
    {
        return json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @param array<array-key, mixed> $value */
    private static function rejectCredentials(array $value): void
    {
        foreach ($value as $key => $entry) {
            if (is_string($key) && preg_match('/(?:^|_)(?:password|secret|token|credential|authorization|cookie|api_key)(?:s|$|_)/i', str_replace('-', '_', $key)) === 1) {
                throw new InvalidArgumentException('DELIVERY_CREDENTIALS_FORBIDDEN');
            }

            if (is_array($entry)) {
                self::rejectCredentials($entry);
            }
        }
    }
}
