<?php

declare(strict_types=1);

namespace Chatom\Http\Internal\Contract;

use Chatom\Support\Internal\Values;
use Illuminate\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use JsonException;
use Packman\Attributes\Internal;

/**
 * Opaque, HMAC-bound history cursor. The Laravel seek token stays inside the
 * envelope; clients only echo the outer string. Anything that is not a valid
 * signed envelope for the list scope is rejected.
 */
#[Internal]
final class HistoryCursor
{
    public const int VERSION = 1;

    public const int MAX_BYTES = 4096;

    public static function wrap(string $scope, string $laravelCursor): string
    {
        $payload = json_encode(
            ['v' => self::VERSION, 's' => $scope, 'c' => $laravelCursor],
            JSON_THROW_ON_ERROR,
        );
        $mac = hash_hmac('sha256', $payload, self::secret());

        return self::b64($mac.'.'.$payload);
    }

    public static function unwrap(?string $encoded, string $scope): ?string
    {
        if ($encoded === null || $encoded === '') {
            return null;
        }

        if (strlen($encoded) > self::MAX_BYTES) {
            HttpError::validation(['cursor' => ['The cursor exceeds the maximum encoded size.']]);
        }

        $decoded = self::unb64($encoded);

        if ($decoded !== null && str_contains($decoded, '.')) {
            [$mac, $payload] = explode('.', $decoded, 2);

            if (hash_equals(hash_hmac('sha256', $payload, self::secret()), $mac)) {
                try {
                    /** @var array{v?: mixed, s?: mixed, c?: mixed} $body */
                    $body = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    HttpError::validation(['cursor' => ['The cursor is malformed.']]);
                }

                if (($body['v'] ?? null) !== self::VERSION || ! is_string($body['s'] ?? null) || ! is_string($body['c'] ?? null)) {
                    HttpError::validation(['cursor' => ['The cursor is malformed.']]);
                }

                if ($body['s'] !== $scope) {
                    HttpError::validation(['cursor' => ['The cursor does not match this list scope.']]);
                }

                return $body['c'];
            }
        }

        HttpError::validation(['cursor' => ['The cursor is malformed or tampered with.']]);
    }

    private static function secret(): string
    {
        return 'base64:'.base64_encode(Values::string(Values::makeAs(Container::getInstance(), 'encrypter', Encrypter::class)->getKey()));
    }

    private static function b64(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function unb64(string $value): ?string
    {
        $padded = strtr($value, '-_', '+/');
        $remainder = strlen($padded) % 4;

        if ($remainder !== 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($padded, true);

        return $decoded === false ? null : $decoded;
    }
}
